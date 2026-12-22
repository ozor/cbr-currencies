<?php

declare(strict_types=1);

namespace App\Domain\Calendar;

use App\Config\CbrRates;
use Psr\Clock\ClockInterface;

/**
 * Knows which dates CBR can have rates for and whether the rates for a date can still change.
 *
 * Dates are compared as calendar days (Y-m-d), and "today" is taken in the CBR time zone,
 * so the result does not depend on the server time zone.
 */
final readonly class RatesCalendar
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function today(): \DateTimeImmutable
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone(CbrRates::TIMEZONE));

        return $this->day($now->format(CbrRates::RATE_REQUEST_DATE_FORMAT));
    }

    public function firstDate(): \DateTimeImmutable
    {
        return $this->day(CbrRates::FIRST_RATES_DATE);
    }

    /**
     * CBR sets tomorrow's rates during the day, so tomorrow is the last date that may have rates.
     */
    public function lastDate(): \DateTimeImmutable
    {
        return $this->today()->add(new \DateInterval('P1D'));
    }

    public function isAvailable(\DateTimeImmutable $date): bool
    {
        return $this->key($date) >= $this->key($this->firstDate())
            && $this->key($date) <= $this->key($this->lastDate());
    }

    /**
     * Rates for past dates never change. For today and tomorrow CBR may still publish a new set.
     */
    public function isFinal(\DateTimeImmutable $date): bool
    {
        return $this->key($date) < $this->key($this->today());
    }

    private function key(\DateTimeImmutable $date): string
    {
        return $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT);
    }

    private function day(string $date): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!'.CbrRates::RATE_REQUEST_DATE_FORMAT, $date);

        if (false === $day) {
            throw new \LogicException(sprintf('Invalid calendar date "%s".', $date));
        }

        return $day;
    }
}
