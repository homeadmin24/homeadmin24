<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ExportTrainingDataCommand;
use App\Entity\AiQueryResponse;
use App\Repository\AiQueryResponseRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class ExportTrainingDataCommandTest extends TestCase
{
    public function testSyntheticJsonlHasNoDiagnosticLinesAndDoesNotMarkRecords(): void
    {
        $response = (new AiQueryResponse())->setQuery('Synthetic question')->setResponse('Synthetic answer')
            ->setContext(['year' => 2025])->setResponseTime(0.1)->setUserRating('good');
        $repository = $this->createMock(AiQueryResponseRepository::class);
        $repository->expects($this->once())->method('findBy')->with(
            ['provider' => 'claude', 'weg' => 11, 'userRating' => 'good'], ['createdAt' => 'ASC'], 1000
        )->willReturn([$response]);
        $repository->expects($this->never())->method('markAsUsedForTraining');
        $tester = new CommandTester(new ExportTrainingDataCommand($repository));
        $this->assertSame(0, $tester->execute(['--weg-id' => '11'], ['verbosity' => OutputInterface::VERBOSITY_NORMAL]));
        $lines = explode("\n", mb_trim($tester->getDisplay()));
        $this->assertCount(1, $lines);
        $record = json_decode($lines[0], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('Synthetic answer', $record['response']);
        $this->assertStringContainsString('Jahr: 2025', $record['prompt']);
    }

    public function testVerboseOutputRetainsExplicitDiagnostics(): void
    {
        $response = (new AiQueryResponse())->setQuery('Synthetic question')->setResponse('Synthetic answer')
            ->setContext([])->setResponseTime(0.1)->setUserRating('good');
        $repository = $this->createMock(AiQueryResponseRepository::class);
        $repository->expects($this->once())->method('findBy')->with(
            ['provider' => 'claude', 'weg' => 11, 'userRating' => 'good'], ['createdAt' => 'ASC'], 1000
        )->willReturn([$response]);
        $repository->expects($this->never())->method('markAsUsedForTraining');
        $tester = new CommandTester(new ExportTrainingDataCommand($repository));
        $tester->execute(['--weg-id' => '11'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $this->assertStringContainsString('Found 1 examples. Exporting', $tester->getDisplay());
    }
}
