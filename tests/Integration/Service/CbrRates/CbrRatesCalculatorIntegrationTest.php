<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\CbrRates;

use App\Contract\RatesProviderInterface;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Service\CbrRates\CbrRateNormalizer;
use App\Service\CbrRates\CbrRatesCalculator;
use App\Service\CbrRates\CbrRatesDenormalizer;
use App\Service\CbrRates\RateFinder;
use App\Service\CbrRates\XmlRateParser;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * Full calculation pipeline on a real CBR XML fixture: XML -> CbrRatesDto -> ExchangeRate -> response DTO.
 * No HTTP, cache or broker: the same parsed snapshot is returned for every date,
 * so the current and the previous rates are equal.
 */
class CbrRatesCalculatorIntegrationTest extends TestCase
{
    private CbrRatesCalculator $calculator;

    protected function setUp(): void
    {
        $parser = new XmlRateParser(new Serializer([new CbrRatesDenormalizer()], [new XmlEncoder()]));
        $snapshot = $parser->parse((string) file_get_contents(__DIR__.'/../../fixtures/cbr_rates_sample.xml'));

        $provider = new class($snapshot) implements RatesProviderInterface {
            public function __construct(private readonly CbrRatesDto $snapshot)
            {
            }

            public function getDailyByDate(\DateTimeImmutable $date): CbrRatesDto
            {
                return $this->snapshot;
            }
        };

        $this->calculator = new CbrRatesCalculator(
            $provider,
            new RateFinder(new NullLogger()),
            new CbrRateNormalizer(),
        );
    }

    public function testCrossRateForCurrencyQuotedPer100Units(): void
    {
        $result = $this->calculator->calculate(new CbrRateRequestDto('2023-10-25', 'USD', 'JPY'));

        // Fixture: USD 93,1234 per 1; JPY 61,2300 per 100 -> 0.6123 per 1; 93.1234 / 0.6123 = 152.0878…
        $this->assertSame(0.6123, $result->getBaseRate()->getValue());
        $this->assertSame(152.0879, $result->getCrossRate()->getValue());
        $this->assertSame('2023-10-25', $result->getRatesDate()->format('Y-m-d'));
    }
}
