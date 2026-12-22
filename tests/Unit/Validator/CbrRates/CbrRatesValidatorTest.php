<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator\CbrRates;

use App\Domain\Calendar\RatesCalendar;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Exception\ValidationException;
use App\Validator\CbrRates\CbrRatesValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Validator\Validation;

class CbrRatesValidatorTest extends TestCase
{
    private const string RANGE_ERROR = 'Date must be between 1992-07-01 and 2026-12-21.';

    private CbrRatesValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new CbrRatesValidator(
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            new RatesCalendar(new MockClock('2026-12-20 12:00:00', 'Europe/Moscow')),
        );
    }

    /**
     * @return array<string, string>
     */
    private function errorsFor(CbrRateRequestDto $dto): array
    {
        try {
            $this->validator->validate($dto);
        } catch (ValidationException $e) {
            return $e->getErrors();
        }

        return [];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function availableDateProvider(): iterable
    {
        yield 'first CBR rates' => ['1992-07-01'];
        yield 'past date' => ['2024-01-15'];
        yield 'today' => ['2026-12-20'];
        yield 'tomorrow' => ['2026-12-21'];
    }

    #[DataProvider('availableDateProvider')]
    public function testAcceptsAvailableDates(string $date): void
    {
        $this->assertSame([], $this->errorsFor(new CbrRateRequestDto($date, 'USD', 'EUR')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unavailableDateProvider(): iterable
    {
        yield 'before first CBR rates' => ['1992-06-30'];
        yield 'day after tomorrow' => ['2026-12-22'];
        yield 'far future' => ['2100-01-01'];
    }

    #[DataProvider('unavailableDateProvider')]
    public function testRejectsDatesOutsideAvailableRange(string $date): void
    {
        $this->assertSame(
            ['date' => self::RANGE_ERROR],
            $this->errorsFor(new CbrRateRequestDto($date, 'USD', 'EUR')),
        );
    }

    public function testWrongDateFormatIsReportedInsteadOfRange(): void
    {
        $this->assertSame(
            ['date' => 'Wrong date format.'],
            $this->errorsFor(new CbrRateRequestDto('20.12.2026', 'USD', 'EUR')),
        );
    }

    public function testReportsRangeAndCurrencyErrorsTogether(): void
    {
        $errors = $this->errorsFor(new CbrRateRequestDto('2100-01-01', 'XXXX', 'EUR'));

        $this->assertSame(self::RANGE_ERROR, $errors['date'] ?? null);
        $this->assertArrayHasKey('code', $errors);
    }
}
