<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CbrRates;

use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\RateNotFoundException;
use App\Service\CbrRates\RateFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RateFinderTest extends TestCase
{
    private RateFinder $rateFinder;
    private \DateTimeImmutable $date;

    protected function setUp(): void
    {
        $this->rateFinder = new RateFinder($this->createMock(LoggerInterface::class));
        $this->date = new \DateTimeImmutable('2023-10-25');
    }

    public function testFindReturnsMatchingRate(): void
    {
        $usdRate = new CbrRateDto('USD', 1, '75.0000', '75.0000');
        $eurRate = new CbrRateDto('EUR', 1, '85.0000', '85.0000');
        $snapshot = new CbrRatesDto($this->date, [$usdRate, $eurRate]);

        $result = $this->rateFinder->find($snapshot, 'USD', $this->date);

        $this->assertSame($usdRate, $result);
    }

    public function testFindReturnsSecondRate(): void
    {
        $usdRate = new CbrRateDto('USD', 1, '75.0000', '75.0000');
        $eurRate = new CbrRateDto('EUR', 1, '85.0000', '85.0000');
        $snapshot = new CbrRatesDto($this->date, [$usdRate, $eurRate]);

        $result = $this->rateFinder->find($snapshot, 'EUR', $this->date);

        $this->assertSame($eurRate, $result);
    }

    public function testFindThrowsRateNotFoundExceptionWhenCodeAbsent(): void
    {
        $usdRate = new CbrRateDto('USD', 1, '75.0000', '75.0000');
        $snapshot = new CbrRatesDto($this->date, [$usdRate]);

        $this->expectException(RateNotFoundException::class);
        $this->expectExceptionMessage('CBR has no rate for EUR (rates in force from 2023-10-25).');

        $this->rateFinder->find($snapshot, 'EUR', $this->date);
    }

    public function testMissingRateIsLoggedAsInfoNotError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info');
        $logger->expects($this->never())->method('error');

        $this->expectException(RateNotFoundException::class);

        (new RateFinder($logger))->find(new CbrRatesDto($this->date, []), 'EUR', $this->date);
    }

    /**
     * CBR data has no rouble: its rate is always 1, whatever the snapshot holds.
     *
     * @return iterable<string, array{string}>
     */
    public static function roubleCodes(): iterable
    {
        yield 'ISO 4217 code' => ['RUB'];
        yield 'legacy code (1991–1998)' => ['RUR'];
    }

    #[DataProvider('roubleCodes')]
    public function testRoubleRateIsOneAndAlwaysReportedAsRub(string $code): void
    {
        $snapshot = new CbrRatesDto($this->date, [new CbrRateDto('USD', 1, '75.0000', '75.0000')]);

        $result = $this->rateFinder->find($snapshot, $code, $this->date);

        $this->assertEquals(new CbrRateDto('RUB', 1, '1.0000', '1.0000'), $result);
    }

    public function testFindThrowsRateNotFoundExceptionWhenSnapshotEmpty(): void
    {
        $snapshot = new CbrRatesDto($this->date, []);

        $this->expectException(RateNotFoundException::class);

        $this->rateFinder->find($snapshot, 'USD', $this->date);
    }
}
