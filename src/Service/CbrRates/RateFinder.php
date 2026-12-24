<?php

declare(strict_types=1);

namespace App\Service\CbrRates;

use App\Config\CbrRates;
use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\RateNotFoundException;
use Psr\Log\LoggerInterface;

final readonly class RateFinder
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Finds the rate of a currency in a CBR snapshot.
     *
     * CBR data has no rouble: every rate is a price in roubles, so the rouble rate is always 1.
     * The legacy code RUR is resolved to RUB, so both give the same result.
     *
     * @throws RateNotFoundException
     */
    public function find(CbrRatesDto $snapshot, string $code, \DateTimeImmutable $date): CbrRateDto
    {
        if (CbrRates::BASE_CURRENCY_CODE_DEFAULT === $code || CbrRates::LEGACY_BASE_CURRENCY_CODE === $code) {
            return new CbrRateDto(
                code: CbrRates::BASE_CURRENCY_CODE_DEFAULT,
                nominal: 1,
                value: '1.0000',
                vunitRate: '1.0000',
            );
        }

        foreach ($snapshot->rates as $rate) {
            if ($rate->code === $code) {
                return $rate;
            }
        }

        $message = sprintf(
            'CBR has no rate for %s (rates in force from %s).',
            $code,
            $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
        );

        // A client error (unknown or unpublished currency), not a failure of the service.
        $this->logger->info($message, ['code' => $code, 'date' => $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT)]);

        throw new RateNotFoundException($message);
    }
}
