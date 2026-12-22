<?php

declare(strict_types=1);

namespace App\Dto\CbrRates;

use App\Config\CbrRates;

final readonly class CbrRateResponseDto
{
    /**
     * @param \DateTimeImmutable $date              requested date
     * @param \DateTimeImmutable $ratesDate         date the CBR rates used for "value" are in force from
     * @param \DateTimeImmutable $previousRatesDate date the CBR rates used for "valuePrev" are in force from
     */
    public function __construct(
        private \DateTimeImmutable $date,
        private \DateTimeImmutable $ratesDate,
        private \DateTimeImmutable $previousRatesDate,
        private CbrRateResponsePropertyDto $rate,
        private CbrRateResponsePropertyDto $baseRate,
        private CbrRateResponsePropertyDto $crossRate,
    ) {
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function getRatesDate(): \DateTimeImmutable
    {
        return $this->ratesDate;
    }

    public function getPreviousRatesDate(): \DateTimeImmutable
    {
        return $this->previousRatesDate;
    }

    public function getRate(): CbrRateResponsePropertyDto
    {
        return $this->rate;
    }

    public function getBaseRate(): CbrRateResponsePropertyDto
    {
        return $this->baseRate;
    }

    public function getCrossRate(): CbrRateResponsePropertyDto
    {
        return $this->crossRate;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date' => $this->getDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            'ratesDate' => $this->getRatesDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            'previousRatesDate' => $this->getPreviousRatesDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            'rate' => $this->getRate()->toArray(),
            'baseRate' => $this->getBaseRate()->toArray(),
            'crossRate' => $this->getCrossRate()->toArray(),
        ];
    }
}
