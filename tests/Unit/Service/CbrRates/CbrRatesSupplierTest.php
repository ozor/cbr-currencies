<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CbrRates;

use App\Dto\CbrRates\CbrRateDto;
use App\Dto\CbrRates\CbrRatesDto;
use App\Service\CbrRates\CbrHttpClient;
use App\Service\CbrRates\CbrRatesSupplier;
use App\Service\CbrRates\XmlRateParser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CbrRatesSupplierTest extends TestCase
{
    private \DateTimeImmutable $date;

    /** @var MockObject&CbrHttpClient */
    private CbrHttpClient $cbrHttpClient;

    /** @var MockObject&XmlRateParser */
    private XmlRateParser $xmlRateParser;

    public function setUp(): void
    {
        $this->date = new \DateTimeImmutable('2023-10-25');

        $this->cbrHttpClient = $this->createMock(CbrHttpClient::class);
        $this->xmlRateParser = $this->createMock(XmlRateParser::class);
    }

    private function supplier(): CbrRatesSupplier
    {
        return new CbrRatesSupplier($this->cbrHttpClient, $this->xmlRateParser);
    }

    public function testReturnsRatesAsPublishedByCbr(): void
    {
        $xmlContent = '<ValCurs></ValCurs>';
        $parsed = new CbrRatesDto($this->date, [new CbrRateDto('USD', 1, '73.1234', '73.1234')]);

        $this->cbrHttpClient
            ->expects($this->once())
            ->method('getDailyXmlByDate')
            ->with($this->date)
            ->willReturn($xmlContent);

        $this->xmlRateParser
            ->expects($this->once())
            ->method('parse')
            ->with($xmlContent)
            ->willReturn($parsed);

        // No synthetic rouble rate: RateFinder provides it, so cached snapshots hold only CBR data.
        $this->assertSame($parsed, $this->supplier()->getDailyByDate($this->date));
    }

    public function testReturnsNullWhenCbrHasNoRatesForDate(): void
    {
        $this->cbrHttpClient->method('getDailyXmlByDate')->willReturn('<ValCurs/>');
        $this->xmlRateParser->method('parse')->willReturn(new CbrRatesDto($this->date, []));

        $this->assertNull($this->supplier()->getDailyByDate($this->date));
    }
}
