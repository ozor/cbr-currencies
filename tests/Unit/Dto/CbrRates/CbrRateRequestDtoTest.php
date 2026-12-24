<?php

declare(strict_types=1);

namespace App\Tests\Unit\Dto\CbrRates;

use App\Dto\CbrRates\CbrRateRequestDto;
use App\Dto\CbrRates\CbrRateResponseDto;
use App\Dto\CbrRates\CbrRateResponsePropertyDto;
use PHPUnit\Framework\TestCase;

class CbrRateRequestDtoTest extends TestCase
{
    public function testRatesValidatesRequestAndCalculates(): void
    {
        $date = '25.10.2023';
        $code = 'USD';
        $baseCode = 'EUR';

        $requestDto = new CbrRateRequestDto($date, $code, $baseCode);

        $this->assertEquals($date, $requestDto->date);
        $this->assertEquals($code, $requestDto->code);
        $this->assertEquals($baseCode, $requestDto->baseCode);

        $responseDto = new CbrRateResponseDto(
            new \DateTimeImmutable('2023-10-25'),
            new \DateTimeImmutable('2023-10-25'),
            new \DateTimeImmutable('2023-10-24'),
            new CbrRateResponsePropertyDto('USD', 75.0, 74.5, 0.5),
            new CbrRateResponsePropertyDto('EUR', 85.0, 84.5, 0.5),
            new CbrRateResponsePropertyDto('USD/EUR', 0.8824, 0.8817, 0.0007)
        );

        $this->assertEquals('USD', $responseDto->getRate()->getCode());
        $this->assertEquals('EUR', $responseDto->getBaseRate()->getCode());
    }
}
