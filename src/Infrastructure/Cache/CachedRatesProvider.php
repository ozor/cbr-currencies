<?php

declare(strict_types=1);

namespace App\Infrastructure\Cache;

use App\Config\CbrRates;
use App\Contract\RatesProviderInterface;
use App\Domain\Calendar\RatesCalendar;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\CbrRatesExceptionInterface;
use App\Service\CbrRates\CbrRatesSupplier;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final readonly class CachedRatesProvider implements RatesProviderInterface
{
    /** Rates for past dates never change. */
    public const int FINAL_RATES_TTL = 30 * 24 * 3600;

    /** Today's and tomorrow's rates: CBR publishes tomorrow's set during the day. */
    public const int FRESH_RATES_TTL = 15 * 60;

    public function __construct(
        private CacheInterface $cache,
        private CbrRatesSupplier $innerProvider,
        private RatesCalendar $calendar,
        private LoggerInterface $logger,
    ) {
    }

    public function getDailyByDate(\DateTimeImmutable $date): ?CbrRatesDto
    {
        $cacheKey = sprintf(
            'CbrRatesDaily.%s',
            $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT)
        );

        $this->logger->info('Attempting to get rates from cache', [
            'cache_key' => $cacheKey,
            'date' => $date->format('Y-m-d'),
        ]);

        try {
            return $this->cache->get(
                $cacheKey,
                function (ItemInterface $item) use ($date, $cacheKey): ?CbrRatesDto {
                    $this->logger->info('Cache miss, fetching from provider', [
                        'cache_key' => $cacheKey,
                    ]);

                    $item->expiresAfter(
                        $this->calendar->isFinal($date) ? self::FINAL_RATES_TTL : self::FRESH_RATES_TTL
                    );

                    $result = $this->innerProvider->getDailyByDate($date);

                    if ($result) {
                        $this->logger->info('Successfully fetched and cached rates', [
                            'cache_key' => $cacheKey,
                            'rates_count' => count($result->rates),
                        ]);
                    } else {
                        $this->logger->warning('No rates returned from provider', [
                            'cache_key' => $cacheKey,
                        ]);
                    }

                    return $result;
                }
            );
        } catch (CbrRatesExceptionInterface $e) {
            // CBR errors from the inner provider are not cache errors: calling CBR again would not help.
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Cache error, falling back to direct provider call', [
                'cache_key' => $cacheKey,
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
            ]);

            return $this->innerProvider->getDailyByDate($date);
        }
    }
}
