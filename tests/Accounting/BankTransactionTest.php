<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\Money;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\BankkontoTyp;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class BankTransactionTest extends TestCase
{
    public function testFingerprintAndImportIdentityPreserveExactSignedRows(): void
    {
        self::assertSame(BankAccount::fingerprint(' DE 12 345 '), BankAccount::fingerprint('de12345'));
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        $author = $this->createMock(User::class);
        $account = new BankAccount($weg, BankkontoTyp::HAUSGELD, BankAccount::fingerprint('DE12345'), null, new \DateTimeImmutable(), $author);
        $secondAccount = new BankAccount($weg, BankkontoTyp::HAUSGELD, BankAccount::fingerprint('DE98765'), 'Second housegeld account', new \DateTimeImmutable(), $author);

        $first = $this->transaction($account, 'row=17', '-12345');
        $same = $this->transaction($account, 'row=17', '-12345');
        $differentAmount = $this->transaction($account, 'row=17', '-12344');
        $reversal = $this->transaction($account, 'row=18', '12345');
        $withoutReference = $this->transaction($account, 'row=19', '-12345');

        self::assertSame(-12345, $first->getAmount()->minorUnits());
        self::assertSame('EUR', $first->getCurrency());
        self::assertNotSame($account->getAccountIdentityHash(), $secondAccount->getAccountIdentityHash());
        self::assertSame(BankkontoTyp::HAUSGELD, $secondAccount->getAccountType());
        self::assertTrue($first->matchesPayload($same));
        self::assertFalse($first->matchesPayload($differentAmount), 'Same account identity cannot hide altered import data.');
        self::assertSame(12345, $reversal->getAmount()->minorUnits());
        self::assertNull($withoutReference->getBankReference());
        self::assertNotSame($first->getSourceRowKey(), $reversal->getSourceRowKey());
    }

    public function testInvalidSourceIdentityIsRejected(): void
    {
        $weg = $this->createMock(Weg::class);
        $author = $this->createMock(User::class);
        $account = new BankAccount($weg, BankkontoTyp::RUECKLAGE, BankAccount::fingerprint('account-2'), null, new \DateTimeImmutable(), $author);

        $this->expectException(\InvalidArgumentException::class);
        $this->transaction($account, 'row=1', '2500', 'not-a-hash');
    }

    private function transaction(BankAccount $account, string $row, string $minorUnits, string $hash = ''): BankTransaction
    {
        return new BankTransaction(
            $account,
            BankTransactionSource::Csv,
            '' === $hash ? str_repeat('a', 64) : $hash,
            $row,
            Money::fromMinorUnits((int) $minorUnits),
            new \DateTimeImmutable('2026-01-05T18:40:00+00:00'),
            null,
            null,
            'Example counterparty',
            'raw bank import',
            null,
            null,
            new \DateTimeImmutable(),
            $this->createMock(User::class),
        );
    }
}
