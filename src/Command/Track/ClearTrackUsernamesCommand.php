<?php declare(strict_types=1);

namespace App\Command\Track;

use App\Repository\TrackRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Leert die Kopie des Benutzernamens in `track.username`. Der Name steht am Konto;
 * die Kopie blieb nach einer Umbenennung auf dem alten Stand. Die Tracks selbst
 * aendern sich nicht.
 */
#[AsCommand(
    name: 'criticalmass:track:clear-usernames',
    description: 'Clear the copied usernames of tracks, the name is read from the account',
)]
class ClearTrackUsernamesCommand extends Command
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the tracks, do not change anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('dry-run')) {
            $io->success(sprintf('Would clear the username of %d track(s).', $this->trackRepository->countStoredUsernames()));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Cleared the username of %d track(s).', $this->trackRepository->clearStoredUsernames()));

        return Command::SUCCESS;
    }
}
