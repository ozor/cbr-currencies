<?php

namespace App\Config;

final readonly class CbrRates
{
    public const RATE_REQUEST_DATE_FORMAT = 'Y-m-d';
    public const RATE_CBR_DATE_FORMAT = 'd/m/Y';
    public const BASE_CURRENCY_CODE_DEFAULT = 'RUR';
    public const CURRENCY_CODE_LENGTH = 3;

    /** CBR sets rates by Moscow time: "today" and "tomorrow" are calculated in this time zone. */
    public const TIMEZONE = 'Europe/Moscow';

    /** First date CBR publishes daily rates for. */
    public const FIRST_RATES_DATE = '1992-07-01';
}
