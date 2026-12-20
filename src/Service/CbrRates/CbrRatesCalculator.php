<?php

declare(strict_types=1);

namespace App\Service\CbrRates;

use App\Config\CbrRates;
use App\Contract\CbrRatesCalculatorInterface;
use App\Contract\RatesProviderInterface;
use App\Domain\Calendar\PreviousTradingDayResolver;
use App\Domain\Currency\Model\ExchangeRate;
use App\Domain\Currency\ValueObject\ExchangeRateValue;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Dto\CbrRates\CbrRateResponseDto;
use App\Dto\CbrRates\CbrRateResponsePropertyDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\RateNotFoundException;

final readonly class CbrRatesCalculator implements CbrRatesCalculatorInterface
{
    public function __construct(
        private RatesProviderInterface $ratesProvider,
        private RateFinder $rateFinder,
        private PreviousTradingDayResolver $previousTradingDayResolver,
        private CbrRateNormalizer $normalizer,
    ) {
    }

    /**
     * @throws \DateMalformedStringException|\Brick\Math\Exception\MathException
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
        $datePrev = $this->previousTradingDayResolver->resolve($date);

        $snapshot = $this->snapshot($date);
        $snapshotPrev = $this->snapshot($datePrev);

        $rate = $this->exchangeRate($snapshot, $requestDto->code, $date);
        $ratePrev = $this->exchangeRate($snapshotPrev, $requestDto->code, $datePrev);
        $baseRate = $this->exchangeRate($snapshot, $requestDto->baseCode, $date);
        $baseRatePrev = $this->exchangeRate($snapshotPrev, $requestDto->baseCode, $datePrev);

        return new CbrRateResponseDto(
            date: $date,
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
        return $this->ratesProvider->getDailyByDate($date) ?? throw new RateNotFoundException();
    }

    private function exchangeRate(CbrRatesDto $snapshot, string $code, \DateTimeImmutable $date): ExchangeRate
    {
        return $this->normalizer->normalize($this->rateFinder->find($snapshot, $code, $date));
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
