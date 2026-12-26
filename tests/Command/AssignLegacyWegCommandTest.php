<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\AssignLegacyWegCommand;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\RechnungRepository;
use App\Repository\WegRepository;
use App\Repository\ZahlungRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class AssignLegacyWegCommandTest extends TestCase
{
    public function testPaymentCannotBeAssignedAcrossLinkedInvoiceWeg(): void
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        $invoice = $this->createMock(Rechnung::class);
        $invoice->method('getId')->willReturn(31);
        $payment = $this->createMock(Zahlung::class);
        $payment->method('getRechnung')->willReturn($invoice);
        $otherWeg = $this->createMock(Weg::class);
        $otherWeg->method('getId')->willReturn(12);
        $invoiceAssignment = new \App\Entity\LegacyWegAssignment(\App\Accounting\Value\LegacyWegSource::Rechnung, 31, $otherWeg);

        $wegs = $this->createMock(WegRepository::class);
        $wegs->method('find')->with(11)->willReturn($weg);
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->method('find')->with(21)->willReturn($payment);
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('forSource')->with(\App\Accounting\Value\LegacyWegSource::Rechnung, 31)->willReturn($invoiceAssignment);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $command = new AssignLegacyWegCommand($wegs, $payments, $this->createMock(RechnungRepository::class), $assignments, $entityManager);
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute(['source-type' => 'zahlung', 'source-id' => '21', 'weg-id' => '11']));
        self::assertStringContainsString('Linked invoice must be explicitly assigned to the same WEG.', $tester->getDisplay());
    }
}
