<?php

declare(strict_types=1);

namespace App\Messenger\Message;

/**
 * Asks to warm up the cached CBR rates snapshot for one date.
 * Dispatched by WarmupRatesCommand, handled asynchronously by WarmupRatesMessageHandler.
 */
final readonly class WarmupRatesMessage
{
    public function __construct(
        public \DateTimeImmutable $date,
    ) {
    }
}
