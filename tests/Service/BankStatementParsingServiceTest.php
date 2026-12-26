<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\DienstleisterRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\ZahlungRepository;
use App\Service\BankStatementParsingService;
use App\Service\ZahlungKategorisierungService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class BankStatementParsingServiceTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ha24-bank-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->projectDir . '/data/dokumente/bank-statements', 0700, true));
        foreach (['synthetic-empty.csv', 'synthetic-transactions.csv'] as $filename) {
            self::assertTrue(copy(\dirname(__DIR__) . '/fixtures/bank/' . $filename, $this->projectDir . '/data/dokumente/bank-statements/' . $filename));
        }
    }

    protected function tearDown(): void
    {
        foreach (['synthetic-empty.csv', 'synthetic-transactions.csv'] as $filename) {
            unlink($this->projectDir . '/data/dokumente/bank-statements/' . $filename);
        }
        rmdir($this->projectDir . '/data/dokumente/bank-statements');
        rmdir($this->projectDir . '/data/dokumente');
        rmdir($this->projectDir . '/data');
        rmdir($this->projectDir);
    }

    public function testUnsafeDocumentPathIsRejectedBeforeImportWrites(): void
    {
        $service = $this->service();
        $document = (new Dokument())->setDateipfad('../outside/synthetic.csv');
        $this->expectException(\InvalidArgumentException::class);
        $service->importTransactions($document);
    }

    public function testSyntheticPreviewPreservesAmountsDatesAndDuplicateFlagsWithoutWrites(): void
    {
        $service = $this->service();
        $result = $service->parseCSVPreview($this->document('synthetic-transactions.csv'));

        $this->assertSame(2, $result['totalCount']);
        $this->assertSame('02.01.2025', $result['dateFrom']);
        $this->assertSame('03.01.2025', $result['dateTo']);
        $this->assertSame(1, $result['incomeCount']);
        $this->assertSame('1.234,56 €', $result['incomeAmount']);
        $this->assertSame(1, $result['expenseCount']);
        $this->assertSame('-42,10 €', $result['expenseAmount']);
        $this->assertSame(2, $result['duplicateCount']);
        $this->assertSame([], $result['newProviders']);
        $this->assertSame(1234.56, $result['allTransactions'][0]['amount']);
        $this->assertSame(-42.1, $result['allTransactions'][1]['amount']);
        $this->assertSame('Synthetic Person', $result['allTransactions'][0]['partner']);
        $this->assertSame('Synthetic Vendor', $result['allTransactions'][1]['partner']);
        $this->assertTrue($result['previewTransactions'][0]['isDuplicate']);
        $this->assertSame('Duplikat', $result['previewTransactions'][1]['status']);
    }

    public function testSameCsvSeesDuplicatesOnlyInsideAssignedWeg(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->method('findOneBy')->willReturn(new Zahlung());
        $providers = $this->createMock(DienstleisterRepository::class);
        $providers->method('findOneBy')->willReturn(new Dienstleister());
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('sourceIdsForWegs')->willReturnCallback(static function ($type, array $wegs): array {
            return 11 === $wegs[0]->getId() ? [1] : [];
        });
        $service = new BankStatementParsingService(
            $entityManager,
            $providers,
            $payments,
            $this->createMock(ZahlungKategorisierungService::class),
            $this->projectDir,
            $assignments,
        );

        $first = $this->document('synthetic-transactions.csv');
        $second = $this->document('synthetic-transactions.csv');
        $otherWeg = $this->createMock(Weg::class);
        $otherWeg->method('getId')->willReturn(12);
        $second->setWeg($otherWeg);

        self::assertSame(2, $service->parseCSVPreview($first)['duplicateCount']);
        self::assertSame(0, $service->parseCSVPreview($second)['duplicateCount']);
    }

    public function testUnassignedLegacyMatchBlocksPreviewAndImportBeforeWrites(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->never())->method('flush');
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->method('findUnassignedByDateAndAmount')->willReturn(new Zahlung());
        $service = new BankStatementParsingService(
            $entityManager,
            $this->createMock(DienstleisterRepository::class),
            $payments,
            $this->createMock(ZahlungKategorisierungService::class),
            $this->projectDir,
            $this->createMock(LegacyWegAssignmentRepository::class),
        );

        foreach (['preview', 'import'] as $operation) {
            try {
                if ('preview' === $operation) {
                    $service->parseCSVPreview($this->document('synthetic-transactions.csv'));
                } else {
                    $service->importTransactions($this->document('synthetic-transactions.csv'));
                }
                self::fail('Unassigned legacy match must block ' . $operation);
            } catch (\DomainException $exception) {
                self::assertStringContainsString('explicit WEG assignment', $exception->getMessage());
            }
        }
    }

    /** @dataProvider emptyOperations */
    public function testEmptyCsvFailsBeforeImportWrites(string $operation): void
    {
        $service = $this->service();
        $document = $this->document('synthetic-empty.csv');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('CSV-Datei enthält keine verarbeitbaren Buchungen');

        if ('import' === $operation) {
            $service->importTransactions($document);
        } else {
            $service->parseCSVPreview($document);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function emptyOperations(): iterable
    {
        yield 'preview' => ['preview'];
        yield 'import with default options' => ['import'];
    }

    public function testSyntheticImportAllKeepsCountsWithoutLoggingBankValues(): void
    {
        $logPath = tempnam(sys_get_temp_dir(), 'ha24-synthetic-import-');
        if (false === $logPath) {
            $this->fail('Unable to create synthetic test log');
        }
        $previousLog = \ini_get('error_log');
        ini_set('error_log', $logPath);
        try {
            $result = $this->service(true)->importTransactions($this->document('synthetic-transactions.csv'), ['import_mode' => 'all']);
            $this->assertSame([
                'imported' => 2,
                'skipped' => 0,
                'newProviders' => 0,
                'categorized' => 0,
                'uncategorized' => 2,
            ], $result);
            $log = file_get_contents($logPath);
            $this->assertIsString($log);
            $this->assertStringContainsString('Processing transaction', $log);
            $this->assertStringNotContainsString('Synthetic Person', $log);
            $this->assertStringNotContainsString('Synthetic Vendor', $log);
            $this->assertStringNotContainsString('1234.56', $log);
            $this->assertStringNotContainsString('-42.1', $log);
        } finally {
            ini_set('error_log', false === $previousLog ? '' : $previousLog);
            unlink($logPath);
        }
    }

    public function testPersistFailureDoesNotLogSensitiveExceptionOrBankValues(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('persist')->willThrowException(new \RuntimeException('SYNTHETIC_SECRET_BANK_PAYLOAD'));
        $entityManager->expects($this->never())->method('flush');
        $result = null;

        $log = $this->captureImportLog(function () use ($entityManager, &$result): void {
            try {
                $this->serviceWithEntityManager($entityManager)->importTransactions($this->document('synthetic-transactions.csv'), ['import_mode' => 'all']);
            } catch (\RuntimeException $exception) {
                $result = $exception;
            }
        });

        $this->assertInstanceOf(\RuntimeException::class, $result);
        $this->assertStringContainsString('Failed to create payment: RuntimeException', $log);
        $this->assertStringNotContainsString('SYNTHETIC_SECRET_BANK_PAYLOAD', $log);
        $this->assertStringNotContainsString('Synthetic Person', $log);
        $this->assertStringNotContainsString('Synthetic Vendor', $log);
    }

    public function testFlushFailureIsRethrownWithoutLoggingSensitiveException(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->exactly(2))->method('persist');
        $failure = new \RuntimeException('SYNTHETIC_SECRET_BANK_PAYLOAD');
        $entityManager->expects($this->once())->method('flush')->willThrowException($failure);
        $caught = null;

        $log = $this->captureImportLog(function () use ($entityManager, &$caught): void {
            try {
                $this->serviceWithEntityManager($entityManager)->importTransactions($this->document('synthetic-transactions.csv'), ['import_mode' => 'all']);
            } catch (\RuntimeException $exception) {
                $caught = $exception;
            }
        });

        $this->assertSame($failure, $caught);
        $this->assertStringContainsString('Flush failed: RuntimeException', $log);
        $this->assertStringNotContainsString('SYNTHETIC_SECRET_BANK_PAYLOAD', $log);
        $this->assertStringNotContainsString('Synthetic Person', $log);
        $this->assertStringNotContainsString('Synthetic Vendor', $log);
    }

    /** @param callable(): void $operation */
    private function captureImportLog(callable $operation): string
    {
        $logPath = tempnam(sys_get_temp_dir(), 'ha24-synthetic-import-');
        if (false === $logPath) {
            $this->fail('Unable to create synthetic test log');
        }
        $previousLog = \ini_get('error_log');
        ini_set('error_log', $logPath);
        try {
            $operation();
            $log = file_get_contents($logPath);
            $this->assertIsString($log);

            return $log;
        } finally {
            ini_set('error_log', false === $previousLog ? '' : $previousLog);
            unlink($logPath);
        }
    }

    private function serviceWithEntityManager(EntityManagerInterface $entityManager): BankStatementParsingService
    {
        $providers = $this->createMock(DienstleisterRepository::class);
        $providers->method('findOneBy')->willReturn(new Dienstleister());
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->method('findOneBy')->willReturn(new Zahlung());
        $categorizer = $this->createMock(ZahlungKategorisierungService::class);
        $categorizer->method('kategorisieren')->willReturn(false);

        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('sourceIdsForWegs')->willReturn([1, 2]);

        return new BankStatementParsingService($entityManager, $providers, $payments, $categorizer, $this->projectDir, $assignments);
    }

    private function service(bool $allowMockWrites = false): BankStatementParsingService
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $nextPaymentId = 1;
        $entityManager->expects($this->exactly($allowMockWrites ? 4 : 0))->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$nextPaymentId): void {
                if ($entity instanceof Zahlung) {
                    (new \ReflectionProperty(Zahlung::class, 'id'))->setValue($entity, $nextPaymentId++);
                }
            });
        $entityManager->expects($this->exactly($allowMockWrites ? 2 : 0))->method('flush');
        $providers = $this->createMock(DienstleisterRepository::class);
        $providers->method('findOneBy')->willReturn(new Dienstleister());
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->method('findOneBy')->willReturn(new Zahlung());
        $categorizer = $this->createMock(ZahlungKategorisierungService::class);
        $categorizer->expects($this->exactly($allowMockWrites ? 2 : 0))->method('kategorisieren')->willReturn(false);

        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('sourceIdsForWegs')->willReturn([1, 2]);

        return new BankStatementParsingService(
            $entityManager,
            $providers,
            $payments,
            $categorizer,
            $this->projectDir,
            $assignments,
        );
    }

    private function document(string $fixture): Dokument
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);

        return (new Dokument())->setDateipfad('bank-statements/' . $fixture)->setWeg($weg);
    }
}
