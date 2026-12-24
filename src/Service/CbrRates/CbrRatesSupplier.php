<?php

declare(strict_types=1);

namespace App\Service\CbrRates;

use App\Contract\CbrRatesSupplierInterface;
use App\Contract\RatesProviderInterface;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\ParseRatesException;
use App\Exception\CbrRates\UpstreamUnavailableException;

readonly class CbrRatesSupplier implements CbrRatesSupplierInterface, RatesProviderInterface
{
    public function __construct(
        private CbrHttpClient $cbrHttpClient,
        private XmlRateParser $xmlRateParser,
    ) {
    }

    /**
     * Returns the CBR rates in force on the date as published (the rouble itself is not among them,
     * see RateFinder), or null when CBR has no rates for it (before the first published date
     * or too far in the future).
     *
     * @throws UpstreamUnavailableException
     * @throws ParseRatesException
     */
    public function getDailyByDate(\DateTimeImmutable $date): ?CbrRatesDto
    {
        $rates = $this->xmlRateParser->parse($this->cbrHttpClient->getDailyXmlByDate($date));

        return [] === $rates->rates ? null : $rates;
    }
}
