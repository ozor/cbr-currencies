<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CbrRates;

use App\Config\CbrRates;
use App\Contract\RatesProviderInterface;
use App\Domain\Calendar\PreviousTradingDayResolver;
use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Dto\CbrRates\CbrRateResponseDto;
use App\Dto\CbrRates\CbrRateResponsePropertyDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\PreviousTradingDayNotFoundException;
use App\Exception\CbrRates\RateNotFoundException;
use App\Service\CbrRates\CbrRateNormalizer;
use App\Service\CbrRates\CbrRatesCalculator;
use App\Service\CbrRates\RateFinder;
use Brick\Math\Exception\MathException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CbrRatesDailyCalculatorTest extends TestCase
{
    private \DateTimeImmutable $date;
    private \DateTimeImmutable $datePrev;

    /** @var MockObject&RatesProviderInterface */
    private RatesProviderInterface $ratesProvider;

    private PreviousTradingDayResolver $previousTradingDayResolver;

    private RateFinder $rateFinder;

    /**
     * @throws \DateMalformedStringException
     */
    public function setUp(): void
    {
        $this->date = new \DateTimeImmutable('2023-10-25');
        $this->datePrev = new \DateTimeImmutable('2023-10-24');

        $this->ratesProvider = $this->createMock(RatesProviderInterface::class);
        // Use a real resolver backed by the mocked rates provider so tests don't mock the readonly class.
        $this->previousTradingDayResolver = new PreviousTradingDayResolver($this->ratesProvider);
        $this->rateFinder = new RateFinder($this->createMock(LoggerInterface::class));
    }

    private function createCalculator(): CbrRatesCalculator
    {
        return new CbrRatesCalculator(
            $this->ratesProvider,
            $this->rateFinder,
            $this->previousTradingDayResolver,
            new CbrRateNormalizer(),
        );
    }

    private function request(string $code, string $baseCode): CbrRateRequestDto
    {
        return new CbrRateRequestDto(
            $this->date->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            $code,
            $baseCode,
        );
    }

    /**
     * @param CbrRateDto[] $current
     * @param CbrRateDto[] $previous
     */
    private function givenSnapshots(array $current, array $previous): void
    {
        $date = $this->date;
        $snapshotCurrent = new CbrRatesDto($this->date, $current);
        $snapshotPrev = new CbrRatesDto($this->datePrev, $previous);

        $this->ratesProvider
            ->method('getDailyByDate')
            ->willReturnCallback(
                fn (\DateTimeImmutable $d): CbrRatesDto => $d->format('Y-m-d') === $date->format('Y-m-d')
                    ? $snapshotCurrent
                    : $snapshotPrev
            );
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function testCalculateRateReturnsExpectedResult(): void
    {
        $requestDto = $this->request('USD', 'EUR');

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

        $result = $this->createCalculator()->calculate($requestDto);

        $expectedResult = new CbrRateResponseDto(
            $this->date,
            new CbrRateResponsePropertyDto('USD', 75.0, 74.5, 0.5),
            new CbrRateResponsePropertyDto('EUR', 85.0, 84.5, 0.5),
            new CbrRateResponsePropertyDto('USD/EUR', 0.8824, 0.8817, 0.0007)
        );

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * CBR quotes JPY per 100 units: Value is the price of 100 JPY, not of one.
     *
     * @throws \DateMalformedStringException
     */
    public function testUsesValuePerUnitForCurrenciesWithNominalGreaterThanOne(): void
    {
        $requestDto = $this->request('USD', 'JPY');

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

        $result = $this->createCalculator()->calculate($requestDto);

        $this->assertEquals(new CbrRateResponsePropertyDto('USD', 90.0, 89.5, 0.5), $result->getRate());
        $this->assertEquals(new CbrRateResponsePropertyDto('JPY', 0.6123, 0.61, 0.0023), $result->getBaseRate());
        // 90 / 0.6123 = 146.98677…; 89.5 / 0.61 = 146.72131…; diff from internal scale = 0.26545971
        $this->assertEquals(new CbrRateResponsePropertyDto('USD/JPY', 146.9868, 146.7213, 0.2655), $result->getCrossRate());
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function testRateToDefaultBaseCurrencyIsPricePerOneUnit(): void
    {
        $requestDto = $this->request('JPY', CbrRates::BASE_CURRENCY_CODE_DEFAULT);

        $this->givenSnapshots(
            current: [
                new CbrRateDto('JPY', 100, '61.2300', '0.6123'),
                new CbrRateDto('RUR', 1, '1.0000', '1.0000'),
            ],
            previous: [
                new CbrRateDto('JPY', 100, '61.0000', '0.6100'),
                new CbrRateDto('RUR', 1, '1.0000', '1.0000'),
            ],
        );

        $result = $this->createCalculator()->calculate($requestDto);

        $this->assertEquals(new CbrRateResponsePropertyDto('JPY', 0.6123, 0.61, 0.0023), $result->getRate());
        $this->assertEquals(new CbrRateResponsePropertyDto('JPY/RUR', 0.6123, 0.61, 0.0023), $result->getCrossRate());
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function testCrossRateOfCurrencyToItselfIsOne(): void
    {
        $requestDto = $this->request('USD', 'USD');

        $this->givenSnapshots(
            current: [new CbrRateDto('USD', 1, '90.0000', '90.0000')],
            previous: [new CbrRateDto('USD', 1, '89.5000', '89.5000')],
        );

        $result = $this->createCalculator()->calculate($requestDto);

        $this->assertEquals(new CbrRateResponsePropertyDto('USD/USD', 1.0, 1.0, 0.0), $result->getCrossRate());
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function testCalculateThrowsWhenSnapshotIsNull(): void
    {
        $date = $this->date;
        $datePrev = $this->datePrev;
        $requestDto = $this->request('USD', 'EUR');

        // Make resolver find $datePrev by returning non-null for the previous date, but ensure
        // the snapshot for the main date is null so the calculator throws RateNotFoundException.
        $this->ratesProvider
            ->method('getDailyByDate')
            ->willReturnCallback(function (\DateTimeImmutable $d) use ($date, $datePrev) {
                if ($d->format('Y-m-d') === $date->format('Y-m-d')) {
                    return null; // main date missing
                }

                if ($d->format('Y-m-d') === $datePrev->format('Y-m-d')) {
                    return new CbrRatesDto($datePrev, []);
                }

                return null;
            });

        $this->expectException(RateNotFoundException::class);

        $this->createCalculator()->calculate($requestDto);
    }

    /**
     * @throws \DateMalformedStringException
     * @throws MathException
     */
    public function testCalculateThrowsWhenResolverCannotFindPreviousTradingDay(): void
    {
        $date = $this->date;
        $requestDto = new CbrRateRequestDto(
            $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            'USD',
            'EUR'
        );

        // When ratesProvider returns null for all previous days, resolver will throw
        $this->ratesProvider
            ->method('getDailyByDate')
            ->willReturn(null);

        $this->expectException(PreviousTradingDayNotFoundException::class);

        $this->createCalculator()->calculate($requestDto);
    }
}
