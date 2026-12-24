<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\TestAiQueryCommand;
use App\Entity\Weg;
use App\Repository\WegRepository;
use App\Service\AiQueryService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TestAiQueryCommandTest extends TestCase
{
    public function testSuccessUsesActualServiceResponseWithoutInventedContextSize(): void
    {
        $service = $this->createMock(AiQueryService::class);
        $weg = $this->createMock(Weg::class);
        $wegs = $this->createMock(WegRepository::class);
        $wegs->method('find')->with(11)->willReturn($weg);
        $service->expects($this->once())->method('answerWithOllama')->with('Synthetic query', $weg)->willReturn([
            'success' => true,
            'query' => 'Synthetic query',
            'answer' => 'Synthetic answer',
            'provider' => 'synthetic',
            'response_time' => 0.01,
            'cost' => 0.0,
            'response_id' => null,
        ]);
        $tester = new CommandTester(new TestAiQueryCommand($service, $wegs));

        $this->assertSame(Command::SUCCESS, $tester->execute(['weg-id' => '11', 'query' => 'Synthetic query']));
        $this->assertStringContainsString('Synthetic answer', $tester->getDisplay());
        $this->assertStringContainsString('Provider: synthetic', $tester->getDisplay());
        $this->assertStringNotContainsString('Context size:', $tester->getDisplay());
    }

    public function testFailureKeepsFailureExitAndActualError(): void
    {
        $service = $this->createMock(AiQueryService::class);
        $weg = $this->createMock(Weg::class);
        $wegs = $this->createMock(WegRepository::class);
        $wegs->method('find')->with(11)->willReturn($weg);
        $service->expects($this->once())->method('answerWithOllama')->with('Synthetic query', $weg)->willReturn([
            'success' => false,
            'query' => 'Synthetic query',
            'error' => 'Synthetic provider unavailable',
        ]);
        $tester = new CommandTester(new TestAiQueryCommand($service, $wegs));

        $this->assertSame(Command::FAILURE, $tester->execute(['weg-id' => '11', 'query' => 'Synthetic query']));
        $this->assertStringContainsString('Synthetic provider unavailable', $tester->getDisplay());
    }
}
