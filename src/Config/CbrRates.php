<?php

declare(strict_types=1);

namespace App\Config;

final readonly class CbrRates
{
    public const string RATE_REQUEST_DATE_FORMAT = 'Y-m-d';
    public const string RATE_CBR_DATE_FORMAT = 'd/m/Y';
    /** ISO 4217 code of the rouble: all CBR rates are prices in roubles. */
    public const string BASE_CURRENCY_CODE_DEFAULT = 'RUB';
    /** Rouble code of 1991–1998, accepted as an alias of RUB for backward compatibility. */
    public const string LEGACY_BASE_CURRENCY_CODE = 'RUR';
    public const int CURRENCY_CODE_LENGTH = 3;

    /** CBR sets rates by Moscow time: "today" and "tomorrow" are calculated in this time zone. */
    public const string TIMEZONE = 'Europe/Moscow';

    /** First date CBR publishes daily rates for. */
    public const string FIRST_RATES_DATE = '1992-07-01';
}
