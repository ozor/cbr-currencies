<?php

declare(strict_types=1);

namespace App\Dto\CbrRates;

/**
 * One block of the API response (rate, base rate or cross rate).
 * Values are already rounded to the display scale by the calculator.
 */
final readonly class CbrRateResponsePropertyDto
{
    public function __construct(
        private string $code,
        private float $value,
        private float $valuePrev,
        private float $diff,
    ) {
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getValue(): float
    {
        return $this->value;
    }

    public function getValuePrev(): float
    {
        return $this->valuePrev;
    }

    public function getDiff(): float
    {
        return $this->diff;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'value' => $this->value,
            'valuePrev' => $this->valuePrev,
            'diff' => $this->diff,
        ];
    }
}
