<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Calendar;

use App\Domain\Calendar\RatesCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

class RatesCalendarTest extends TestCase
{
    private function calendar(string $now = '2026-12-20 12:00:00'): RatesCalendar
    {
        return new RatesCalendar(new MockClock($now, 'Europe/Moscow'));
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    public function testTodayIsTakenInMoscowTimeZone(): void
    {
        // 22:30 UTC on 2026-12-20 is already 01:30 on 2026-12-21 in Moscow.
        $calendar = new RatesCalendar(new MockClock('2026-12-20 22:30:00', 'UTC'));

        $this->assertSame('2026-12-21', $calendar->today()->format('Y-m-d'));
        $this->assertSame('00:00:00', $calendar->today()->format('H:i:s'));
    }

    public function testLastDateIsTomorrow(): void
    {
        $this->assertSame('2026-12-21', $this->calendar()->lastDate()->format('Y-m-d'));
    }

    public function testFirstDateIsFirstCbrRatesDate(): void
    {
        $this->assertSame('1992-07-01', $this->calendar()->firstDate()->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function availabilityProvider(): iterable
    {
        yield 'before first CBR rates' => ['1992-06-30', false];
        yield 'first CBR rates' => ['1992-07-01', true];
        yield 'past date' => ['2024-01-15', true];
        yield 'today' => ['2026-12-20', true];
        yield 'tomorrow' => ['2026-12-21', true];
        yield 'day after tomorrow' => ['2026-12-22', false];
    }

    #[DataProvider('availabilityProvider')]
    public function testIsAvailable(string $date, bool $expected): void
    {
        $this->assertSame($expected, $this->calendar()->isAvailable(self::day($date)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function finalityProvider(): iterable
    {
        yield 'past date' => ['2024-01-15', true];
        yield 'yesterday' => ['2026-12-19', true];
        yield 'today' => ['2026-12-20', false];
        yield 'tomorrow' => ['2026-12-21', false];
    }

    #[DataProvider('finalityProvider')]
    public function testIsFinal(string $date, bool $expected): void
    {
        $this->assertSame($expected, $this->calendar()->isFinal(self::day($date)));
    }

    public function testTimeOfDayOfComparedDateDoesNotMatter(): void
    {
        $calendar = $this->calendar();

        $this->assertTrue($calendar->isAvailable(self::day('2026-12-21 23:59:59')));
        $this->assertFalse($calendar->isFinal(self::day('2026-12-20 00:00:00')));
    }
}
