<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Service\InvoiceProcessingService;
use App\Service\Parser\ParserFactory;
use App\Service\Parser\ParserInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class InvoiceProcessingLoggingTest extends TestCase
{
    public function testParserFailureLogsOnlyTechnicalMetadataAndPreservesException(): void
    {
        $document = $this->document();
        $failure = new \RuntimeException('SYNTHETIC_PRIVATE_INVOICE_CONTENT');
        $parser = $this->createMock(ParserInterface::class);
        $parser->method('canParse')->willReturn(true);
        $parser->method('parse')->willThrowException($failure);
        $factory = $this->createMock(ParserFactory::class);
        $factory->method('createParser')->willReturn($parser);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Failed to parse document', [
            'document_id' => null,
            'exception_class' => \RuntimeException::class,
        ]);
        $service = new InvoiceProcessingService($factory, $entityManager, $logger);

        try {
            $service->processDocument($document);
            self::fail('Parser failure must not be converted to success');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testSuccessfulParserDoesNotLogFilenameVendorOrInvoiceNumber(): void
    {
        $document = $this->document();
        $invoice = $this->createMock(Rechnung::class);
        $invoice->method('getId')->willReturn(321);
        $parser = $this->createMock(ParserInterface::class);
        $parser->method('canParse')->willReturn(true);
        $parser->method('parse')->willReturn($invoice);
        $factory = $this->createMock(ParserFactory::class);
        $factory->method('createParser')->willReturn($parser);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->exactly(2))->method('persist')->willReturnCallback(static function (object $entity): void {
            if ($entity instanceof LegacyWegAssignment) {
                self::assertSame(LegacyWegSource::Rechnung, $entity->getSourceType());
                self::assertSame(321, $entity->getSourceId());
                self::assertSame(11, $entity->getWeg()->getId());
            } else {
                self::assertInstanceOf(Rechnung::class, $entity);
            }
        });
        $entityManager->expects($this->once())->method('flush');
        $entityManager->expects($this->once())->method('wrapInTransaction')
            ->willReturnCallback(static function (callable $callback) use ($entityManager): mixed {
                return $callback($entityManager);
            });
        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context = []) use (&$messages): void {
            $messages[] = [$message, $context];
        });
        $service = new InvoiceProcessingService($factory, $entityManager, $logger);

        self::assertSame($invoice, $service->processDocument($document));
        self::assertSame($invoice, $document->getRechnung());
        self::assertSame([
            ['Parsing document', ['document_id' => null]],
            ['Successfully created Rechnung', ['document_id' => null]],
        ], $messages);
    }

    public function testBatchResultDoesNotExposeParserExceptionText(): void
    {
        $document = $this->document();
        $parser = $this->createMock(ParserInterface::class);
        $parser->method('canParse')->willReturn(true);
        $parser->method('parse')->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_INVOICE_CONTENT'));
        $factory = $this->createMock(ParserFactory::class);
        $factory->method('createParser')->willReturn($parser);
        $service = new InvoiceProcessingService(
            $factory,
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame([
            null => ['success' => false, 'error' => 'Dokument konnte nicht verarbeitet werden.'],
        ], $service->processMultipleDocuments([$document]));
    }

    private function document(): Dokument
    {
        $provider = (new Dienstleister())
            ->setBezeichnung('SYNTHETIC_PRIVATE_VENDOR')
            ->setParserEnabled(true);

        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);

        return (new Dokument())
            ->setKategorie('rechnungen')
            ->setDateiname('SYNTHETIC_PRIVATE_FILENAME.pdf')
            ->setDienstleister($provider)
            ->setWeg($weg);
    }
}
