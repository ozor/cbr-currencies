<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CbrRates;

use App\Domain\Currency\Exception\InvalidExchangeRateException;
use App\Dto\CbrRates\CbrRateDto;
use App\Service\CbrRates\CbrRateNormalizer;
use PHPUnit\Framework\TestCase;

class CbrRateNormalizerTest extends TestCase
{
    public function testNormalizesCurrencyCode(): void
    {
        $normalizer = new CbrRateNormalizer();

        $rate = new CbrRateDto(
            code: 'usd',
            nominal: 1,
            value: '92.1234',
            vunitRate: '92.1234',
        );

        $exchangeRate = $normalizer->normalize($rate);

        self::assertSame('USD', $exchangeRate->currencyCode()->value());
        self::assertSame('RUB', $exchangeRate->baseCurrencyCode()->value());
    }

    public function testNormalizesValuePerUnitFromValueAndNominal(): void
    {
        $normalizer = new CbrRateNormalizer();

        // VunitRate intentionally differs from Value / Nominal to prove which one is used.
        $rate = new CbrRateDto(
            code: 'JPY',
            nominal: 100,
            value: '61.2300',
            vunitRate: '0.6100',
        );

        $exchangeRate = $normalizer->normalize($rate);

        self::assertSame('0.6123', $exchangeRate->valuePerUnit()->toDisplayString());
    }

    public function testDoesNotUseRawValueWhenNominalIsNotOne(): void
    {
        $normalizer = new CbrRateNormalizer();

        $rate = new CbrRateDto(
            code: 'JPY',
            nominal: 100,
            value: '61.2300',
            vunitRate: '0.6123',
        );

        $exchangeRate = $normalizer->normalize($rate);

        self::assertNotSame('61.2300', $exchangeRate->valuePerUnit()->toDisplayString());
        self::assertSame('0.6123', $exchangeRate->valuePerUnit()->toDisplayString());
    }

    public function testKeepsFullPrecisionForSmallPerUnitValues(): void
    {
        $normalizer = new CbrRateNormalizer();

        // e.g. a currency quoted per 10 000 units
        $rate = new CbrRateDto(
            code: 'VND',
            nominal: 10000,
            value: '34.5678',
            vunitRate: '0.00345678',
        );

        $exchangeRate = $normalizer->normalize($rate);

        self::assertSame('0.00345678', $exchangeRate->valuePerUnit()->toInternalString());
    }

    public function testThrowsWhenCurrencyCodeIsInvalid(): void
    {
        $normalizer = new CbrRateNormalizer();

        $rate = new CbrRateDto(
            code: 'USDX',
            nominal: 1,
            value: '92.1234',
            vunitRate: '92.1234',
        );

        $this->expectException(\InvalidArgumentException::class);

        $normalizer->normalize($rate);
    }

    public function testThrowsWhenNominalIsNotPositive(): void
    {
        $normalizer = new CbrRateNormalizer();

        $rate = new CbrRateDto(
            code: 'USD',
            nominal: 0,
            value: '92.1234',
            vunitRate: '92.1234',
        );

        $this->expectException(InvalidExchangeRateException::class);

        $normalizer->normalize($rate);
    }
}
