<?php declare(strict_types=1);

namespace App\Command\Photo;

use App\Criticalmass\Image\PhotoGps\TrackPositionWithdrawal;
use App\Entity\Track;
use App\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gleicht den Bestand an: Fotopositionen aus beschnittenen, ausgeblendeten und
 * geloeschten Tracks. Fuer neue Aenderungen macht das der TrackPhotoPositionSubscriber.
 *
 * Die Ausgabe nennt nur Kennungen, keine Positionen.
 */
#[AsCommand(
    name: 'criticalmass:photos:withdraw-track-positions',
    description: 'Remove photo positions taken from parts of tracks that are no longer public',
)]
class WithdrawTrackPositionsCommand extends Command
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly TrackPositionWithdrawal $trackPositionWithdrawal,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report which photos would lose their position');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $rows = [];
        /** @var array<int, true> $withdrawnIds zwei Tracks koennen dasselbe Foto betreffen */
        $withdrawnIds = [];

        foreach ($this->trackRepository->findIdsWithWithdrawnPoints() as $trackId) {
            $track = $this->entityManager->find(Track::class, $trackId);

            if (null === $track) {
                continue;
            }

            $changes = $this->trackPositionWithdrawal->changes($track);

            if ([] !== $changes) {
                $withdrawn = array_keys(array_filter($changes, static fn (array $change): bool => null === $change['position']));
                $moved = array_keys(array_filter($changes, static fn (array $change): bool => null !== $change['position']));
                $rows[] = [$trackId, implode(', ', $withdrawn), implode(', ', $moved)];
                $withdrawnIds += array_fill_keys($withdrawn, true);

                if (!$dryRun) {
                    $this->trackPositionWithdrawal->withdraw($track);
                }
            }

            $this->entityManager->clear();
        }

        $io->table(['Track', 'Photos without position', 'Photos moved to another track'], $rows);
        $io->success(sprintf($dryRun ? '%d photos would lose their position, nothing changed.' : 'Removed the position of %d photos.', \count($withdrawnIds)));

        return Command::SUCCESS;
    }
}
