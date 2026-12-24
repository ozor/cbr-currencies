<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\WarmupRatesCommand;
use App\Domain\Calendar\RatesCalendar;
use App\Messenger\Message\WarmupRatesMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class WarmupRatesCommandTest extends TestCase
{
    /** 23:30 UTC is already 2024-01-16 in Moscow (UTC+3). */
    private const string NOW_UTC = '2024-01-15 23:30:00';

    /** @var MockObject&MessageBusInterface */
    private MessageBusInterface $messageBus;

    private CommandTester $commandTester;

    /** @var list<string> dates of dispatched messages */
    private array $dispatchedDates = [];

    protected function setUp(): void
    {
        $this->dispatchedDates = [];
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->messageBus
            ->method('dispatch')
            ->willReturnCallback(function (WarmupRatesMessage $message): Envelope {
                $this->dispatchedDates[] = $message->date->format('Y-m-d');

                return new Envelope($message);
            });

        $calendar = new RatesCalendar(new MockClock(self::NOW_UTC, 'UTC'));
        $this->commandTester = new CommandTester(new WarmupRatesCommand($this->messageBus, $calendar));
    }

    /**
     * Command output with line breaks and padding collapsed: SymfonyStyle wraps long messages
     * by the terminal width, which differs between machines (80 columns in CI).
     */
    private function display(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->commandTester->getDisplay());
    }

    public function testByDefaultQueues180DaysUpToTodayInMoscow(): void
    {
        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertCount(180, $this->dispatchedDates);
        $this->assertSame('2024-01-16', $this->dispatchedDates[0]);
        $this->assertStringContainsString('Queued 180 warmup messages.', $this->display());
    }

    public function testQueuesEveryCalendarDayIncludingWeekends(): void
    {
        // 2024-01-08 (Mon) … 2024-01-14 (Sun)
        $this->commandTester->execute([
            'start-date' => '2024-01-14',
            '--days' => '7',
        ]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertSame(
            ['2024-01-14', '2024-01-13', '2024-01-12', '2024-01-11', '2024-01-10', '2024-01-09', '2024-01-08'],
            $this->dispatchedDates,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidStartDates(): iterable
    {
        yield 'not a date' => ['invalid-date'];
        yield 'wrong format' => ['10.01.2024'];
        yield 'overflowing day' => ['2024-02-30'];
        yield 'before the first CBR rates' => ['1992-06-30'];
        yield 'after tomorrow' => ['2024-01-18'];
    }

    #[DataProvider('invalidStartDates')]
    public function testFailsWithInvalidStartDate(string $startDate): void
    {
        $this->commandTester->execute(['start-date' => $startDate]);

        $this->assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
        $this->assertSame([], $this->dispatchedDates);
        $this->assertStringContainsString('between 1992-07-01 and 2024-01-17', $this->display());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDays(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
        yield 'fraction' => ['1.5'];
    }

    #[DataProvider('invalidDays')]
    public function testFailsWithInvalidDays(string $days): void
    {
        $this->commandTester->execute(['start-date' => '2024-01-10', '--days' => $days]);

        $this->assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
        $this->assertSame([], $this->dispatchedDates);
        $this->assertStringContainsString('--days must be a positive integer.', $this->display());
    }
}
