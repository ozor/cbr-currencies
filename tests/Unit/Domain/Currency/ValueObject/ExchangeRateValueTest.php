<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Currency\ValueObject;

use App\Domain\Currency\Exception\InvalidExchangeRateException;
use App\Domain\Currency\ValueObject\ExchangeRateValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExchangeRateValueTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function perUnitProvider(): iterable
    {
        yield 'nominal 1 keeps value' => ['92.1234', 1, '92.12340000'];
        yield 'nominal 10' => ['12.3456', 10, '1.23456000'];
        yield 'nominal 100' => ['61.2300', 100, '0.61230000'];
        yield 'nominal 10000' => ['34.5678', 10000, '0.00345678'];
    }

    #[DataProvider('perUnitProvider')]
    public function testPerUnitDividesByNominal(string $value, int $nominal, string $expected): void
    {
        $perUnit = ExchangeRateValue::fromString($value)->perUnit($nominal);

        self::assertSame($expected, $perUnit->toInternalString());
    }

    public function testPerUnitRejectsZeroNominal(): void
    {
        $this->expectException(InvalidExchangeRateException::class);

        ExchangeRateValue::fromString('61.2300')->perUnit(0);
    }

    public function testPerUnitRejectsNegativeNominal(): void
    {
        $this->expectException(InvalidExchangeRateException::class);

        ExchangeRateValue::fromString('61.2300')->perUnit(-100);
    }

    public function testDivideByCalculatesCrossRateAtInternalScale(): void
    {
        $usd = ExchangeRateValue::fromString('90');
        $jpy = ExchangeRateValue::fromString('0.6123');

        $cross = $usd->divideBy($jpy);

        self::assertSame('146.98677119', $cross->toInternalString());
        self::assertSame('146.9868', $cross->toDisplayString());
    }

    public function testMinusReturnsSignedDelta(): void
    {
        $current = ExchangeRateValue::fromString('89.5');
        $previous = ExchangeRateValue::fromString('90');

        $delta = $current->minus($previous);

        self::assertTrue($delta->isNegative());
        self::assertSame('-0.5000', $delta->toDisplayString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'comma decimal separator' => ['92,1234'];
        yield 'not a number' => ['abc'];
    }

    #[DataProvider('invalidValueProvider')]
    public function testFromStringRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidExchangeRateException::class);

        ExchangeRateValue::fromString($value);
    }
}
