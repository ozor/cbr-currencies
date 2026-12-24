<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CbrRates;

use App\Config\CbrRates;
use App\Contract\RatesProviderInterface;
use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Dto\CbrRates\CbrRateResponseDto;
use App\Dto\CbrRates\CbrRateResponsePropertyDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\RateNotFoundException;
use App\Service\CbrRates\CbrRateNormalizer;
use App\Service\CbrRates\CbrRatesCalculator;
use App\Service\CbrRates\RateFinder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The scenario follows real CBR data for Monday 2024-01-15:
 *  - CBR returns the set in force since Saturday 2024-01-13 (set on Friday, used on Sat, Sun and Mon);
 *  - the previous set is the one in force on 2024-01-12, the day before 2024-01-13.
 */
class CbrRatesDailyCalculatorTest extends TestCase
{
    private const string DATE = '2024-01-15';
    private const string RATES_DATE = '2024-01-13';
    private const string PREVIOUS_REQUEST_DATE = '2024-01-12';
    private const string PREVIOUS_RATES_DATE = '2024-01-12';

    /** @var MockObject&RatesProviderInterface */
    private RatesProviderInterface $ratesProvider;

    /** @var list<string> dates the calculator asked the provider for */
    private array $requestedDates = [];

    public function setUp(): void
    {
        $this->ratesProvider = $this->createMock(RatesProviderInterface::class);
        $this->requestedDates = [];
    }

    private function createCalculator(): CbrRatesCalculator
    {
        return new CbrRatesCalculator(
            $this->ratesProvider,
            new RateFinder($this->createMock(LoggerInterface::class)),
            new CbrRateNormalizer(),
        );
    }

    private function request(string $code, string $baseCode): CbrRateRequestDto
    {
        return new CbrRateRequestDto(self::DATE, $code, $baseCode);
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    /**
     * @param array<string, ?CbrRatesDto> $snapshotsByRequestedDate
     */
    private function givenProvider(array $snapshotsByRequestedDate): void
    {
        $this->ratesProvider
            ->method('getDailyByDate')
            ->willReturnCallback(function (\DateTimeImmutable $date) use ($snapshotsByRequestedDate): ?CbrRatesDto {
                $key = $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT);
                $this->requestedDates[] = $key;

                if (!array_key_exists($key, $snapshotsByRequestedDate)) {
                    $this->fail(sprintf('Unexpected request for rates on %s.', $key));
                }

                return $snapshotsByRequestedDate[$key];
            });
    }

    /**
     * @param CbrRateDto[] $current
     * @param CbrRateDto[] $previous
     */
    private function givenSnapshots(array $current, array $previous): void
    {
        $this->givenProvider([
            self::DATE => new CbrRatesDto(self::day(self::RATES_DATE), $current),
            self::PREVIOUS_REQUEST_DATE => new CbrRatesDto(self::day(self::PREVIOUS_RATES_DATE), $previous),
        ]);
    }

    public function testCalculateRateReturnsExpectedResult(): void
    {
        $this->givenSnapshots(
            current: [
                new CbrRateDto('USD', 1, '75.0000', '75.0000'),
                new CbrRateDto('EUR', 1, '85.0000', '85.0000'),
            ],
            previous: [
                new CbrRateDto('USD', 1, '74.5000', '74.5000'),
                new CbrRateDto('EUR', 1, '84.5000', '84.5000'),
            ],
        );

        $result = $this->createCalculator()->calculate($this->request('USD', 'EUR'));

        $expectedResult = new CbrRateResponseDto(
            self::day(self::DATE),
            self::day(self::RATES_DATE),
            self::day(self::PREVIOUS_RATES_DATE),
            new CbrRateResponsePropertyDto('USD', 75.0, 74.5, 0.5),
            new CbrRateResponsePropertyDto('EUR', 85.0, 84.5, 0.5),
            new CbrRateResponsePropertyDto('USD/EUR', 0.8824, 0.8817, 0.0007)
        );

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * On Monday "yesterday" (Sunday) has the same set as Monday, so comparing with it always gave diff 0.
     */
    public function testComparesWithSetInForceBeforeCurrentSetTookEffect(): void
    {
        $this->givenSnapshots(
            current: [new CbrRateDto('USD', 1, '88.1324', '88.1324')],
            previous: [new CbrRateDto('USD', 1, '88.7818', '88.7818')],
        );

        $result = $this->createCalculator()->calculate($this->request('USD', 'USD'));

        $this->assertSame([self::DATE, self::PREVIOUS_REQUEST_DATE], $this->requestedDates);
        $this->assertEquals(new CbrRateResponsePropertyDto('USD', 88.1324, 88.7818, -0.6494), $result->getRate());

        $array = $result->toArray();
        $this->assertSame(self::DATE, $array['date']);
        $this->assertSame(self::RATES_DATE, $array['ratesDate']);
        $this->assertSame(self::PREVIOUS_RATES_DATE, $array['previousRatesDate']);
    }

    /**
     * New Year holidays: the set of 2023-12-30 is in force until 2024-01-09,
     * so on 2024-01-10 the previous set is 2023-12-30, not the calendar "yesterday".
     */
    public function testPreviousSetSkipsHolidays(): void
    {
        $this->givenProvider([
            '2024-01-10' => new CbrRatesDto(self::day('2024-01-10'), [new CbrRateDto('USD', 1, '90.4040', '90.4040')]),
            '2024-01-09' => new CbrRatesDto(self::day('2023-12-30'), [new CbrRateDto('USD', 1, '89.6883', '89.6883')]),
        ]);

        $result = $this->createCalculator()->calculate(new CbrRateRequestDto('2024-01-10', 'USD', 'USD'));

        $this->assertSame('2023-12-30', $result->getPreviousRatesDate()->format('Y-m-d'));
        $this->assertEquals(new CbrRateResponsePropertyDto('USD', 90.404, 89.6883, 0.7157), $result->getRate());
    }

    /**
     * CBR quotes JPY per 100 units: Value is the price of 100 JPY, not of one.
     */
    public function testUsesValuePerUnitForCurrenciesWithNominalGreaterThanOne(): void
    {
        $this->givenSnapshots(
            current: [
                new CbrRateDto('USD', 1, '90.0000', '90.0000'),
                new CbrRateDto('JPY', 100, '61.2300', '0.6123'),
            ],
            previous: [
                new CbrRateDto('USD', 1, '89.5000', '89.5000'),
                new CbrRateDto('JPY', 100, '61.0000', '0.6100'),
            ],
        );

        $result = $this->createCalculator()->calculate($this->request('USD', 'JPY'));

        $this->assertEquals(new CbrRateResponsePropertyDto('USD', 90.0, 89.5, 0.5), $result->getRate());
        $this->assertEquals(new CbrRateResponsePropertyDto('JPY', 0.6123, 0.61, 0.0023), $result->getBaseRate());
        // 90 / 0.6123 = 146.98677…; 89.5 / 0.61 = 146.72131…; diff from internal scale = 0.26545971
        $this->assertEquals(new CbrRateResponsePropertyDto('USD/JPY', 146.9868, 146.7213, 0.2655), $result->getCrossRate());
    }

    public function testRateToDefaultBaseCurrencyIsPricePerOneUnit(): void
    {
        $this->givenSnapshots(
            current: [
                new CbrRateDto('JPY', 100, '61.2300', '0.6123'),
            ],
            previous: [
                new CbrRateDto('JPY', 100, '61.0000', '0.6100'),
            ],
        );

        $result = $this->createCalculator()->calculate($this->request('JPY', CbrRates::BASE_CURRENCY_CODE_DEFAULT));

        $this->assertEquals(new CbrRateResponsePropertyDto('JPY', 0.6123, 0.61, 0.0023), $result->getRate());
        $this->assertEquals(new CbrRateResponsePropertyDto('RUB', 1.0, 1.0, 0.0), $result->getBaseRate());
        $this->assertEquals(new CbrRateResponsePropertyDto('JPY/RUB', 0.6123, 0.61, 0.0023), $result->getCrossRate());
    }

    public function testLegacyRurCodeIsAnAliasOfRub(): void
    {
        $this->givenSnapshots(
            current: [new CbrRateDto('USD', 1, '90.0000', '90.0000')],
            previous: [new CbrRateDto('USD', 1, '89.5000', '89.5000')],
        );

        $result = $this->createCalculator()->calculate($this->request('USD', CbrRates::LEGACY_BASE_CURRENCY_CODE));

        $this->assertEquals(new CbrRateResponsePropertyDto('RUB', 1.0, 1.0, 0.0), $result->getBaseRate());
        $this->assertEquals(new CbrRateResponsePropertyDto('USD/RUB', 90.0, 89.5, 0.5), $result->getCrossRate());
    }

    public function testCrossRateOfCurrencyToItselfIsOne(): void
    {
        $this->givenSnapshots(
            current: [new CbrRateDto('USD', 1, '90.0000', '90.0000')],
            previous: [new CbrRateDto('USD', 1, '89.5000', '89.5000')],
        );

        $result = $this->createCalculator()->calculate($this->request('USD', 'USD'));

        $this->assertEquals(new CbrRateResponsePropertyDto('USD/USD', 1.0, 1.0, 0.0), $result->getCrossRate());
    }

    public function testThrowsWhenCbrHasNoRatesForDate(): void
    {
        $this->givenProvider([self::DATE => null]);

        $this->expectException(RateNotFoundException::class);
        $this->expectExceptionMessage('CBR has no rates for 2024-01-15.');

        $this->createCalculator()->calculate($this->request('USD', 'EUR'));
    }

    /**
     * The very first CBR set (1992-07-01) has no previous one.
     */
    public function testThrowsWhenCbrHasNoPreviousRates(): void
    {
        $this->givenProvider([
            self::DATE => new CbrRatesDto(self::day(self::RATES_DATE), [new CbrRateDto('USD', 1, '88.1324', '88.1324')]),
            self::PREVIOUS_REQUEST_DATE => null,
        ]);

        $this->expectException(RateNotFoundException::class);
        $this->expectExceptionMessage('CBR has no rates for 2024-01-12.');

        $this->createCalculator()->calculate($this->request('USD', 'USD'));
    }

    public function testThrowsWhenCurrencyIsMissingFromSnapshot(): void
    {
        $this->givenSnapshots(
            current: [new CbrRateDto('USD', 1, '90.0000', '90.0000')],
            previous: [new CbrRateDto('USD', 1, '89.5000', '89.5000')],
        );

        $this->expectException(RateNotFoundException::class);
        $this->expectExceptionMessage('CBR has no rate for EUR (rates in force from 2024-01-13).');

        $this->createCalculator()->calculate($this->request('USD', 'EUR'));
    }
}
