<?php

declare(strict_types=1);

namespace App\Validator\CbrRates;

use App\Config\CbrRates;
use App\Domain\Calendar\RatesCalendar;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Exception\ValidationException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class CbrRatesValidator implements CbrRatesValidatorInterface
{
    public function __construct(
        private ValidatorInterface $symfonyValidator,
        private RatesCalendar $calendar,
    ) {
    }

    public function validate(CbrRateRequestDto $dto): void
    {
        $validationErrors = [];

        foreach ($this->symfonyValidator->validate($dto) as $violation) {
            $validationErrors[$violation->getPropertyPath()] = (string) $violation->getMessage();
        }

        // The format is checked by the constraints above; the range depends on the current date.
        if (!isset($validationErrors['date']) && null !== $error = $this->dateRangeError($dto->date)) {
            $validationErrors['date'] = $error;
        }

        if ([] !== $validationErrors) {
            throw new ValidationException($validationErrors);
        }
    }

    private function dateRangeError(string $date): ?string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!'.CbrRates::RATE_REQUEST_DATE_FORMAT, $date);

        if (false === $parsed || $this->calendar->isAvailable($parsed)) {
            return null;
        }

        return sprintf(
            'Date must be between %s and %s.',
            $this->calendar->firstDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            $this->calendar->lastDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
        );
    }
}
