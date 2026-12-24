<?php

declare(strict_types=1);

namespace App\Service\CbrRates;

use App\Config\CbrRates;
use App\Contract\CbrRatesCalculatorInterface;
use App\Contract\RatesProviderInterface;
use App\Domain\Currency\Model\ExchangeRate;
use App\Domain\Currency\ValueObject\ExchangeRateValue;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Dto\CbrRates\CbrRateResponseDto;
use App\Dto\CbrRates\CbrRateResponsePropertyDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\RateNotFoundException;
use Brick\Math\Exception\MathException;

final readonly class CbrRatesCalculator implements CbrRatesCalculatorInterface
{
    public function __construct(
        private RatesProviderInterface $ratesProvider,
        private RateFinder $rateFinder,
        private CbrRateNormalizer $normalizer,
    ) {
    }

    /**
     * @throws RateNotFoundException|MathException|\DateInvalidOperationException
     */
    public function calculate(CbrRateRequestDto $requestDto): CbrRateResponseDto
    {
        $parsed = \DateTimeImmutable::createFromFormat(
            CbrRates::RATE_REQUEST_DATE_FORMAT,
            $requestDto->date,
        );

        // Date is already validated by CbrRatesValidator; false is unreachable in normal flow.
        if (false === $parsed) {
            throw new \UnexpectedValueException(sprintf('Invalid date format: %s', $requestDto->date));
        }

        $date = $parsed->setTime(0, 0);

        // CBR returns the rates in force on the date. The previous set is the one in force
        // the day before the current set took effect: this skips weekends and holidays
        // without a calendar of our own.
        $snapshot = $this->snapshot($date);
        $snapshotPrev = $this->snapshot($snapshot->tradingDate->sub(new \DateInterval('P1D')));

        $rate = $this->exchangeRate($snapshot, $requestDto->code);
        $ratePrev = $this->exchangeRate($snapshotPrev, $requestDto->code);
        $baseRate = $this->exchangeRate($snapshot, $requestDto->baseCode);
        $baseRatePrev = $this->exchangeRate($snapshotPrev, $requestDto->baseCode);

        return new CbrRateResponseDto(
            date: $date,
            ratesDate: $snapshot->tradingDate,
            previousRatesDate: $snapshotPrev->tradingDate,
            rate: $this->property(
                $rate->currencyCode()->value(),
                $rate->valuePerUnit(),
                $ratePrev->valuePerUnit(),
            ),
            baseRate: $this->property(
                $baseRate->currencyCode()->value(),
                $baseRate->valuePerUnit(),
                $baseRatePrev->valuePerUnit(),
            ),
            crossRate: $this->property(
                sprintf('%s/%s', $rate->currencyCode()->value(), $baseRate->currencyCode()->value()),
                $rate->valuePerUnit()->divideBy($baseRate->valuePerUnit()),
                $ratePrev->valuePerUnit()->divideBy($baseRatePrev->valuePerUnit()),
            ),
        );
    }

    private function snapshot(\DateTimeImmutable $date): CbrRatesDto
    {
        return $this->ratesProvider->getDailyByDate($date)
            ?? throw new RateNotFoundException(sprintf('CBR has no rates for %s.', $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT)));
    }

    private function exchangeRate(CbrRatesDto $snapshot, string $code): ExchangeRate
    {
        return $this->normalizer->normalize($this->rateFinder->find($snapshot, $code, $snapshot->tradingDate));
    }

    /**
     * Rounds to the display scale only here; diff is calculated from unrounded values.
     */
    private function property(string $code, ExchangeRateValue $value, ExchangeRateValue $valuePrev): CbrRateResponsePropertyDto
    {
        return new CbrRateResponsePropertyDto(
            code: $code,
            value: (float) $value->toDisplayString(),
            valuePrev: (float) $valuePrev->toDisplayString(),
            diff: (float) $value->minus($valuePrev)->toDisplayString(),
        );
    }
}
