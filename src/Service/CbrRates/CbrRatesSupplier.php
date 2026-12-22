<?php

namespace App\Service\CbrRates;

use App\Config\CbrRates;
use App\Contract\CbrRatesSupplierInterface;
use App\Contract\RatesProviderInterface;
use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\ParseRatesException;

readonly class CbrRatesSupplier implements CbrRatesSupplierInterface, RatesProviderInterface
{
    public function __construct(
        private CbrHttpClient $cbrHttpClient,
        private XmlRateParser $xmlRateParser,
    ) {
    }

    /**
     * Returns the rates in force on the date, or null when CBR has no rates for it
     * (before the first published date or too far in the future).
     *
     * @throws ParseRatesException
     */
    public function getDailyByDate(\DateTimeImmutable $date): ?CbrRatesDto
    {
        $xml = $this->cbrHttpClient->getDailyXmlByDate($date);

        $rates = $this->xmlRateParser->parse($xml);

        if ([] === $rates->rates) {
            return null;
        }

        $rurRate = new CbrRateDto(
            code: CbrRates::BASE_CURRENCY_CODE_DEFAULT,
            nominal: 1,
            value: '1.0000',
            vunitRate: '1.0000',
        );

        return new CbrRatesDto(
            tradingDate: $rates->tradingDate,
            rates: array_merge($rates->rates, [$rurRate])
        );
    }
}
