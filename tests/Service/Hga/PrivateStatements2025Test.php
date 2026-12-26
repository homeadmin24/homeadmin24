<?php

declare(strict_types=1);

namespace App\Tests\Service\Hga;

use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegMembershipRecord;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\CanonicalHgaReportService;
use App\Service\Hga\HgaServiceInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Environment;

/**
 * Calculates all statements for 2025 from frozen private data and compares every amount and every
 * other printed word, including the distribution keys, with the statements sent to the owners. Real data stays outside the repository, so the test is skipped
 * where it is missing. It runs on an in-memory database and never touches the local one.
 */
final class PrivateStatements2025Test extends KernelTestCase
{
    private const SNAPSHOT = '/evaluation/regression/hga-2025-sent-20260429';
    private const DRAFT_NOTICE = ['Accounting-Entwurf', '·', 'Referenzfreigabe', 'und', 'dokumentierte', 'Prüfpunkte', 'sind', 'noch', 'offen.'];
    private const TEMPLATES = ['eigentuemer' => 'hga/pdf_report.html.twig', 'mieter' => 'hga/pdf_report_mieter.html.twig'];

    /**
     * The own process keeps the database setting and the kernel away from other tests.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testEveryAmountAndTextMatchesTheSentStatements(): void
    {
        $directory = $this->snapshotDirectory();
        $this->useInMemoryDatabase();
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $this->load($manager, $this->json($directory . '/data.private.json'));

        $hga = self::getContainer()->get(HgaServiceInterface::class);
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(HgaServiceInterface::class, $hga);
        self::assertInstanceOf(Environment::class, $twig);

        $actual = $words = [];
        foreach ($manager->getRepository(WegEinheit::class)->findBy([], ['nummer' => 'ASC']) as $unit) {
            foreach (self::TEMPLATES as $type => $template) {
                $html = $twig->render($template, [
                    'data' => $hga->generateReportData($unit, 2025, $type),
                    'generatedAt' => new \DateTime('2026-04-29'),
                    'renderer' => 'chrome',
                ]);
                $actual[$unit->getNummer() . '_' . $type] = $this->amounts($html);
                $words[$unit->getNummer() . '_' . $type] = $this->words($html);
            }
        }

        $expected = $this->json($directory . '/amounts.private.json');
        self::assertCount(8, $expected);
        self::assertSame(array_keys($expected), array_keys($actual));
        $differences = [];
        foreach ($expected as $statement => $amounts) {
            self::assertNotEmpty($amounts);
            if ($amounts !== $actual[$statement]) {
                $differences[] = $this->describe($statement, $amounts, $actual[$statement]);
            }
        }
        self::assertSame([], $differences, implode("\n", $differences));
        $this->assertSameWords($this->json($directory . '/texts.private.json'), $words);
    }

    /**
     * The new preview calculates exactly instead of with floating point numbers. The sent statements
     * stay the reference, and every accepted difference is listed separately next to them.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testExactPreviewDiffersOnlyWhereDocumented(): void
    {
        $directory = $this->snapshotDirectory();
        $this->useInMemoryDatabase();
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        $expected = $this->json($directory . '/amounts.private.json');
        $actual = $words = [];
        $differences = [];
        $tables = $this->json($directory . '/data.private.json');
        foreach (self::TEMPLATES as $type => $template) {
            foreach ($this->preview($tables, $type) as $number => $report) {
                $statement = $number . '_' . $type;
                $html = $twig->render($template, ['data' => $report, 'generatedAt' => new \DateTime('2026-04-29'), 'accountingDraft' => true, 'renderer' => 'chrome']);
                $actual[$statement] = $this->amounts($html);
                $words[$statement] = $this->words($html);
                self::assertCount(\count($expected[$statement]), $actual[$statement], $statement);
                foreach ($expected[$statement] as $position => $amount) {
                    if ($amount !== $actual[$statement][$position]) {
                        $differences[$statement][] = ['position' => $position + 1, 'sent' => $amount, 'exact' => $actual[$statement][$position]];
                    }
                }
            }
        }
        self::assertCount(8, $actual);
        self::assertSame($this->json($directory . '/preview-differences.private.json'), $differences);

        $texts = $this->json($directory . '/texts.private.json');
        foreach ($words as $statement => $printed) {
            $start = array_search(self::DRAFT_NOTICE[0], $printed, true);
            self::assertIsInt($start, $statement);
            self::assertSame(self::DRAFT_NOTICE, array_splice($words[$statement], $start, \count(self::DRAFT_NOTICE)));
            // The amounts are compared above, so only the documented ones may differ here.
            foreach ($texts[$statement] as $position => $word) {
                if ($this->isAmount($word) && $this->isAmount($words[$statement][$position] ?? '')) {
                    $words[$statement][$position] = $word;
                }
            }
        }
        $this->assertSameWords($texts, $words);
    }

    /**
     * @param array<string, list<array<string, scalar|null>>> $tables
     *
     * @return array<string, array<string, mixed>>
     */
    private function preview(array $tables, string $type): array
    {
        $payments = [];
        foreach ($tables['zahlung'] as $row) {
            $amount = (int) str_replace('.', '', (string) $row['betrag']);
            unset($row['betrag']);
            $payments[] = ['entry_id' => (int) $row['id'], 'entry_revision' => 1, 'review_status' => 'proposed', 'source_sha256' => str_repeat('a', 64), 'amount_minor_units' => $amount, 'amount_basis' => 'bank_movement', 'metadata' => $row];
        }
        unset($tables['zahlung'], $tables['wirtschaftsplan_config']);
        $weg = new Weg();
        $wegId = (int) $tables['weg'][0]['id'];
        (new \ReflectionProperty($weg, 'id'))->setValue($weg, $wegId);
        $actor = new User();
        (new \ReflectionProperty($actor, 'id'))->setValue($actor, 1);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        (new \ReflectionProperty($period, 'id'))->setValue($period, 1);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($actor);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn(new WegMembershipRecord($actor, $weg, [WegMembershipRole::Accountant]));
        $payload = ['weg_id' => $wegId, 'year' => 2025, 'tables' => $tables, 'accounting_payments' => $payments, 'blockers' => []];
        $snapshot = new AccountingHgaInputSnapshot($period, 'hga-input-v1', $payload, ['source' => 'frozen'], $actor, new \DateTimeImmutable('2026-04-29'));

        return (new CanonicalHgaReportService(new WegMembershipAccess($security, $memberships), \dirname(__DIR__, 3)))->generate($snapshot, $type)['reports'];
    }

    private function snapshotDirectory(): string
    {
        $directory = (getenv('HOMEADMIN24_LOCAL_DIR') ?: \dirname(__DIR__, 4) . '/homeadmin24-local') . self::SNAPSHOT;
        if (!is_dir($directory)) {
            self::markTestSkipped('The private statements for 2025 are not on this machine.');
        }

        return $directory;
    }

    private function useInMemoryDatabase(): void
    {
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'AI_ENABLED' => 'false'] as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    /** @param array<string, list<array<string, scalar|null>>> $tables */
    private function load(EntityManagerInterface $manager, array $tables): void
    {
        $connection = $manager->getConnection();
        self::assertTrue($connection->getParams()['memory'] ?? false, 'This test must only write to an in-memory database.');
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $columns = [];
                foreach ($row as $column => $value) {
                    $columns[$connection->quoteSingleIdentifier($column)] = $value;
                }
                $connection->insert($connection->quoteSingleIdentifier($table), $columns);
            }
        }
    }

    /**
     * Names only the statement and position of a difference, because the words are private.
     *
     * @param array<string, list<string>> $expected
     * @param array<string, list<string>> $actual
     */
    private function assertSameWords(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        self::assertSame(array_keys($expected), array_keys($actual));
        foreach ($expected as $statement => $words) {
            self::assertGreaterThan(300, \count($words));
            foreach ($words as $position => $word) {
                self::assertTrue($word === ($actual[$statement][$position] ?? null), \sprintf('%s: word %d differs.', $statement, $position + 1));
            }
            self::assertCount(\count($words), $actual[$statement], $statement);
        }
    }

    private function isAmount(string $word): bool
    {
        return 1 === preg_match('/^-?\d{1,3}(?:\.\d{3})*,\d{2}$/D', $word);
    }

    /** @return list<string> every printed word in order, without the title of the browser window */
    private function words(string $html): array
    {
        $text = (string) preg_replace('~<(style|script|title)\b.*?</\1>~s', '', $html);

        return preg_split('/\s+/u', html_entity_decode((string) preg_replace('~<[^>]+>~', ' ', $text), \ENT_QUOTES | \ENT_HTML5), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<string> every amount in the order it is printed */
    private function amounts(string $html): array
    {
        $text = (string) preg_replace('~<(style|script)\b.*?</\1>~s', '', $html);
        $text = html_entity_decode(strip_tags((string) preg_replace('~<[^>]+>~', ' $0', $text)));
        preg_match_all('/(?<![\d.,])-?\d{1,3}(?:\.\d{3})*,\d{2}(?!\d)/', $text, $matches);

        return $matches[0];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     */
    private function describe(string $statement, array $expected, array $actual): string
    {
        $position = 0;
        while (isset($expected[$position], $actual[$position]) && $expected[$position] === $actual[$position]) {
            ++$position;
        }

        return \sprintf('%s: amount %d is %s instead of %s (%d amounts instead of %d).', $statement, $position + 1, $actual[$position] ?? 'missing', $expected[$position] ?? 'nothing', \count($actual), \count($expected));
    }

    /** @return array<string, mixed> */
    private function json(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
