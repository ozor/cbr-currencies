<?php

declare(strict_types=1);

namespace App\Dto\CbrRates;

final readonly class CbrRatesDto
{
    /**
     * $tradingDate is the date the rates are in force from (ValCurs/@Date).
     * It may be earlier than the requested date: weekends and holidays reuse the last set.
     *
     * @param CbrRateDto[] $rates
     */
    public function __construct(
        public \DateTimeImmutable $tradingDate,
        public array $rates,
    ) {
    }
}
