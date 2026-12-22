<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\WarmupRatesCommand;
use App\Messenger\Message\WarmupRatesMessage;
use DG\BypassFinals;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class WarmupRatesCommandTest extends TestCase
{
    /** @var MockObject&MessageBusInterface */
    private MessageBusInterface $messageBus;

    private CommandTester $commandTester;
    private Envelope $envelope;

    protected function setUp(): void
    {
        BypassFinals::enable();

        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->envelope = new Envelope(new \stdClass());

        $command = new WarmupRatesCommand($this->messageBus);
        $this->commandTester = new CommandTester($command);
    }

    public function testExecuteDispatchesWarmupMessagesForPeriod(): void
    {
        $this->messageBus->expects($this->atLeast(1))
            ->method('dispatch')
            ->with($this->isInstanceOf(WarmupRatesMessage::class))
            ->willReturn($this->envelope);

        $this->commandTester->execute([]);

        $this->assertEquals(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('отправлен', $output);
    }

    public function testExecuteWithCustomDateAndDays(): void
    {
        $this->messageBus->expects($this->atLeast(1))
            ->method('dispatch')
            ->with($this->isInstanceOf(WarmupRatesMessage::class))
            ->willReturn($this->envelope);

        $this->commandTester->execute([
            'start-date' => '2024-01-10',
            '--days' => '5',
        ]);

        $this->assertEquals(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('2024-01-10', $output);
    }

    public function testExecuteDispatchesMessageForEveryCalendarDay(): void
    {
        // Период 2024-01-08 (пн) … 2024-01-14 (вс): 7 дней, включая субботу и воскресенье
        $dates = [];
        $this->messageBus
            ->method('dispatch')
            ->willReturnCallback(function (WarmupRatesMessage $message) use (&$dates) {
                $dates[] = $message->date->format('Y-m-d');

                return $this->envelope;
            });

        $this->commandTester->execute([
            'start-date' => '2024-01-14',
            '--days' => '7',
        ]);

        $this->assertSame(
            ['2024-01-14', '2024-01-13', '2024-01-12', '2024-01-11', '2024-01-10', '2024-01-09', '2024-01-08'],
            $dates,
        );
        $this->assertStringNotContainsString('Пропуск', $this->commandTester->getDisplay());
        $this->assertEquals(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testExecuteReturnsSuccessStatus(): void
    {
        $this->messageBus->method('dispatch')->willReturn($this->envelope);

        $this->commandTester->execute([
            'start-date' => '2024-06-30',
            '--days' => '1',
        ]);

        $this->assertEquals(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testExecuteFailsWithInvalidDate(): void
    {
        $this->commandTester->execute([
            'start-date' => 'invalid-date',
        ]);

        $this->assertEquals(Command::FAILURE, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Неверный формат даты', $output);
    }
}
