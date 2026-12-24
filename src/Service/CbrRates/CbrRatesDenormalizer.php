<?php

declare(strict_types=1);

namespace App\Service\CbrRates;

use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Exception\CbrRates\ParseRatesException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

final class CbrRatesDenormalizer implements DenormalizerInterface
{
    public const string DATE = '@Date';
    public const string DATE_FORMAT = '!d.m.Y';
    public const string VALUTE = 'Valute';
    public const string CODE = 'CharCode';
    public const string NOMINAL = 'Nominal';
    public const string VALUE = 'Value';
    public const string VUNIT_RATE = 'VunitRate';

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): CbrRatesDto
    {
        // CBR answers "Error in parameters" without a date for dates it cannot serve.
        if (!is_array($data) || !is_string($data[self::DATE] ?? null)) {
            throw new ParseRatesException('CBR response has no rates date.');
        }

        $tradingDate = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $data[self::DATE]);

        if (false === $tradingDate) {
            throw new ParseRatesException(sprintf('Failed to parse trading date "%s" with format "%s"', $data[self::DATE], self::DATE_FORMAT));
        }

        return new CbrRatesDto(
            $tradingDate,
            $this->denormalizeRates($this->valutes($data))
        );
    }

    /**
     * An empty ValCurs (no rates for the date) has no Valute element at all,
     * and a single Valute is decoded as one record instead of a list.
     *
     * @param array<int|string, mixed> $data
     *
     * @return array<int|string, mixed>
     */
    private function valutes(array $data): array
    {
        $valutes = $data[self::VALUTE] ?? [];

        if (!is_array($valutes)) {
            return [];
        }

        return isset($valutes[self::CODE]) ? [$valutes] : $valutes;
    }

    /**
     * @param array<int|string, mixed> $rates
     *
     * @return CbrRateDto[]
     */
    private function denormalizeRates(array $rates): array
    {
        return array_map(function ($rate) {
            return new CbrRateDto(
                $rate[self::CODE],
                (int) $rate[self::NOMINAL],
                $this->normalizeDecimalString($rate[self::VALUE]),
                $this->normalizeDecimalString($rate[self::VUNIT_RATE]),
            );
        }, $rates);
    }

    /**
     * Converts CBR decimal format into normalized dot-decimal string format.
     */
    private function normalizeDecimalString(string $value): string
    {
        return str_replace(',', '.', trim($value));
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return CbrRatesDto::class === $type;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            CbrRatesDto::class => true,
        ];
    }
}
