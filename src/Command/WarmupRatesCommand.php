<?php

declare(strict_types=1);

namespace App\Command;

use App\Config\CbrRates;
use App\Domain\Calendar\RatesCalendar;
use App\Messenger\Message\WarmupRatesMessage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues a WarmupRatesMessage per calendar day into the async transport; the worker loads the rates into the cache.
 *
 * Usage:
 *  - last 180 days up to today (Moscow time): `php bin/console app:cbr:warmup-rates`
 *  - 30 days up to a given date:              `php bin/console app:cbr:warmup-rates 2024-01-10 --days=30` (or `-d 30`)
 *
 * Every calendar day is queued, weekends included: the API accepts any date.
 */
#[AsCommand(
    name: 'app:cbr:warmup-rates',
    description: 'Queues CBR rates warmup for a period of days into the async transport',
)]
final class WarmupRatesCommand extends Command
{
    private const int DEFAULT_DAYS = 180;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RatesCalendar $calendar,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('start-date', InputArgument::OPTIONAL, 'Last day of the period (YYYY-MM-DD); today in Moscow time by default')
            ->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Number of days, counting back from start-date', (string) self::DEFAULT_DAYS)
        ;
    }

    /**
     * @throws ExceptionInterface|\DateMalformedIntervalStringException|\DateInvalidOperationException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $startDate = $this->startDate($input->getArgument('start-date'));
        if (null === $startDate) {
            $io->error(sprintf(
                'start-date must be a date in YYYY-MM-DD format between %s and %s.',
                $this->calendar->firstDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
                $this->calendar->lastDate()->format(CbrRates::RATE_REQUEST_DATE_FORMAT),
            ));

            return Command::FAILURE;
        }

        $days = $this->days($input->getOption('days'));
        if (null === $days) {
            $io->error('--days must be a positive integer.');

            return Command::FAILURE;
        }

        $io->title('CBR rates warmup');
        $io->info(sprintf('Queueing %d days up to %s', $days, $startDate->format(CbrRates::RATE_REQUEST_DATE_FORMAT)));

        for ($i = 0; $i < $days; ++$i) {
            $date = $startDate->sub(new \DateInterval(sprintf('P%dD', $i)));
            $this->messageBus->dispatch(new WarmupRatesMessage($date));
            $io->writeln(sprintf('Queued: %s', $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT)));
        }

        $io->success(sprintf('Queued %d warmup messages.', $days));
        $io->note('The worker processes them asynchronously; follow its log with "make logs-worker".');

        return Command::SUCCESS;
    }

    private function startDate(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value) {
            return $this->calendar->today();
        }

        if (!is_string($value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!'.CbrRates::RATE_REQUEST_DATE_FORMAT, $value);

        // The round trip rejects overflowing dates such as 2024-02-30.
        if (false === $date || $date->format(CbrRates::RATE_REQUEST_DATE_FORMAT) !== $value) {
            return null;
        }

        return $this->calendar->isAvailable($date) ? $date : null;
    }

    private function days(mixed $value): ?int
    {
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }

        $days = (int) $value;

        return $days > 0 ? $days : null;
    }
}
