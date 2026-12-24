<?php

declare(strict_types=1);

namespace App\Contract;

use App\Dto\CbrRates\CbrRatesDto;

interface RatesProviderInterface
{
    public function getDailyByDate(\DateTimeImmutable $date): ?CbrRatesDto;
}
