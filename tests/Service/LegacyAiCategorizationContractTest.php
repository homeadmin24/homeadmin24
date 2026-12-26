<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Kostenkonto;
use App\Entity\KostenkontoVorschlag;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\KategorisierungCorrectionRepository;
use App\Repository\KostenkontoRepository;
use App\Repository\KostenkontoVorschlagRepository;
use App\Repository\ZahlungRepository;
use App\Repository\ZahlungskategorieRepository;
use App\Service\OllamaService;
use App\Service\ZahlungKategorisierungService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class LegacyAiCategorizationContractTest extends TestCase
{
    public function testEarlierHeatingBranchRetainsExistingAccountSelection(): void
    {
        $account = (new Kostenkonto())->setNummer('006000');
        $accounts = $this->createMock(KostenkontoRepository::class);
        $accounts->expects($this->once())->method('findOneBy')->with(['nummer' => '006000'])->willReturn($account);
        $service = (new \ReflectionClass(ZahlungKategorisierungService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($service, 'kostenkontoRepository'))->setValue($service, $accounts);
        $method = new \ReflectionMethod($service, 'findKostenkonto');

        $this->assertSame($account, $method->invoke($service, 'synthetic', 'synthetic', 'heizung'));
    }

    public function testAiResultIsOnlyStoredAsSuggestionAndLeavesThePaymentUnchanged(): void
    {
        $account = (new Kostenkonto())->setNummer('synthetic')->setIsActive(true);
        $accounts = $this->createMock(KostenkontoRepository::class);
        $accounts->expects($this->once())->method('findBy')->with(['isActive' => true])->willReturn([]);
        $accounts->expects($this->once())->method('findOneBy')->with(['nummer' => 'synthetic'])->willReturn($account);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $suggestion = null;
        $entityManager->expects($this->once())->method('persist')->willReturnCallback(static function (object $entity) use (&$suggestion): void {
            $suggestion = $entity;
        });
        $entityManager->expects($this->never())->method('flush');
        $ai = $this->createMock(OllamaService::class);
        $ai->method('isEnabled')->willReturn(true);
        $ai->expects($this->once())->method('suggestKostenkonto')->willReturn([
            'kostenkonto' => 'synthetic', 'confidence' => 0.8, 'reasoning' => 'Synthetic suggestion',
        ]);
        $service = new ZahlungKategorisierungService(
            $this->createMock(ZahlungskategorieRepository::class), $accounts, $entityManager,
            $this->createMock(ZahlungRepository::class), $this->createMock(KategorisierungCorrectionRepository::class),
            $ai, new NullLogger(), $this->createMock(KostenkontoVorschlagRepository::class), true,
        );
        $payment = (new Zahlung())->setBezeichnung('Synthetic payment')->setBetrag('-42.10')->setDatum(new \DateTime('2025-01-03'));

        $this->assertFalse($service->kategorisieren($payment, $this->weg()), 'Still not fully categorized without a main category.');
        $this->assertNull($payment->getKostenkonto());
        $this->assertNull($payment->getAiConfidence());
        $this->assertNull($payment->getAiReasoning());
        $this->assertInstanceOf(KostenkontoVorschlag::class, $suggestion);
        $this->assertSame($payment, $suggestion->getZahlung());
        $this->assertSame($account, $suggestion->getKostenkonto());
        $this->assertSame('0.80', $suggestion->getConfidence());
        $this->assertSame('Synthetic suggestion', $suggestion->getReasoning());
        $this->assertSame('-42.10', $payment->getBetrag());
    }

    /**
     * @dataProvider providerPayloads
     *
     * @param array<array-key, mixed>                                               $payload
     * @param array{kostenkonto: string, confidence: float, reasoning: string}|null $expected
     */
    public function testProviderFieldSchemaIsValidatedBeforeDomainUse(array $payload, ?array $expected): void
    {
        $service = (new \ReflectionClass(ZahlungKategorisierungService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'validateAiCategorization');
        $this->assertSame($expected, $method->invoke($service, $payload));
    }

    /** @return iterable<string, array{array<array-key, mixed>, array{kostenkonto: string, confidence: float, reasoning: string}|null}> */
    public static function providerPayloads(): iterable
    {
        $valid = ['kostenkonto' => 'synthetic', 'confidence' => 0.8, 'reasoning' => 'Synthetic suggestion'];
        yield 'valid' => [$valid, $valid];
        yield 'extra keys not copied' => [$valid + ['unexpected' => 'synthetic'], $valid];
        yield 'integer confidence normalized' => [array_replace($valid, ['confidence' => 1]), array_replace($valid, ['confidence' => 1.0])];
        yield 'missing fields' => [[], null];
        yield 'wrong account type' => [array_replace($valid, ['kostenkonto' => 42]), null];
        yield 'empty account' => [array_replace($valid, ['kostenkonto' => ' ']), null];
        yield 'string confidence rejected' => [array_replace($valid, ['confidence' => '0.8']), null];
        yield 'negative confidence' => [array_replace($valid, ['confidence' => -0.1]), null];
        yield 'excess confidence' => [array_replace($valid, ['confidence' => 1.1]), null];
        yield 'nonfinite confidence' => [array_replace($valid, ['confidence' => \INF]), null];
        yield 'wrong reasoning type' => [array_replace($valid, ['reasoning' => []]), null];
    }

    /** @dataProvider amounts */
    public function testOnlyKnownNumericAmountsReachLegacyAiWithoutChangingStoredValue(?string $amount, ?float $expected): void
    {
        $accountRepository = $this->createMock(KostenkontoRepository::class);
        $accountRepository->expects(null === $expected ? $this->never() : $this->once())
            ->method('findBy')->with(['isActive' => true])->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->never())->method('flush');
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->expects($this->never())->method('createQueryBuilder');
        $corrections = $this->createMock(KategorisierungCorrectionRepository::class);
        $corrections->expects($this->never())->method('findByPartnerPattern');
        $ai = $this->createMock(OllamaService::class);
        $answer = ['kostenkonto' => 'synthetic', 'confidence' => 0.8, 'reasoning' => 'Synthetic suggestion'];
        $expectation = $ai->expects(null === $expected ? $this->never() : $this->once())->method('suggestKostenkonto');
        if (null !== $expected) {
            $expectation->with('Synthetic payment', '', $expected, [], [], [])->willReturn($answer);
        }

        $service = new ZahlungKategorisierungService(
            $this->createMock(ZahlungskategorieRepository::class),
            $accountRepository,
            $entityManager,
            $payments,
            $corrections,
            $ai,
            new NullLogger(),
            $this->createMock(KostenkontoVorschlagRepository::class),
        );
        $payment = (new Zahlung())->setBezeichnung('Synthetic payment');
        if (null !== $amount) {
            $payment->setBetrag($amount);
        }
        $method = new \ReflectionMethod($service, 'tryAiCategorization');

        $this->assertSame(null === $expected ? null : $answer, $method->invoke($service, $payment, $this->weg()));
        $this->assertSame($amount, $payment->getBetrag());
    }

    /** @return iterable<string, array{string|null, float|null}> */
    public static function amounts(): iterable
    {
        yield 'expense sign retained' => ['-42.10', -42.1];
        yield 'income sign retained' => ['12.34', 12.34];
        yield 'known zero retained' => ['0.00', 0.0];
        yield 'unknown not zero' => [null, null];
        yield 'invalid not zero' => ['synthetic-invalid', null];
        yield 'nonfinite not forwarded' => ['1e999', null];
        yield 'localized input not guessed' => ['12,34', null];
    }

    private function weg(): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);

        return $weg;
    }
}
