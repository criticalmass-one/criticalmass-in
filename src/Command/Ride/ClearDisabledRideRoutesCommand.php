<?php declare(strict_types=1);

namespace App\Command\Ride;

use App\Repository\RideRouteRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Leert Verlauf und Höhen von Routenverläufen 30 Tage, nachdem ein anderes Konto sie
 * ersetzt oder entfernt hat (oder das Zusammenführen doppelter Touren sie deaktiviert hat).
 * Die Zeilen selbst bleiben stehen und halten fest, wer wann etwas geändert hat. Wer seinen
 * eigenen Verlauf ersetzt oder entfernt, leert ihn sofort (RideRouteManager); Zeilen aus der
 * Zeit davor holt der Befehl nach.
 */
#[AsCommand(
    name: 'criticalmass:ride-routes:clear-disabled',
    description: 'Clear the course of ride routes disabled more than 30 days ago',
)]
class ClearDisabledRideRoutesCommand extends Command
{
    public const int RETENTION_DAYS = 30;

    public function __construct(
        private readonly RideRouteRepository $rideRouteRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the ride routes, do not change anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $disabledBefore = new \DateTime(sprintf('-%d days', self::RETENTION_DAYS));

        if ($input->getOption('dry-run')) {
            $io->success(sprintf('Would clear %d ride route(s).', $this->rideRouteRepository->countCoursesDisabledBefore($disabledBefore)));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Cleared %d ride route(s).', $this->rideRouteRepository->clearCoursesDisabledBefore($disabledBefore)));

        return Command::SUCCESS;
    }
}
