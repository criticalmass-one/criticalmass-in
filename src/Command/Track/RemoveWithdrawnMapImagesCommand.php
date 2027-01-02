<?php declare(strict_types=1);

namespace App\Command\Track;

use App\Criticalmass\StaticMap\StaticMapImageRegistry;
use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Entfernt Kartenbilder zurueckgezogener Strecken, die beim ersten Versuch nicht weggingen
 * (maps.jetzt nicht erreichbar, Zeit abgelaufen). Gehoert stuendlich in die crontab.
 */
#[AsCommand(
    name: 'criticalmass:tracks:remove-withdrawn-map-images',
    description: 'Remove the map images of withdrawn tracks that are still stored at maps.jetzt',
)]
class RemoveWithdrawnMapImagesCommand extends Command
{
    private const int LIMIT = 1_000;

    public function __construct(
        private readonly StaticMapUrlGenerator $staticMapUrlGenerator,
        private readonly StaticMapImageRegistry $registry,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show how many images are waiting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('dry-run')) {
            $io->writeln(sprintf('%d image(s) waiting.', $this->registry->countWithdrawn()));

            return Command::SUCCESS;
        }

        $removed = $this->staticMapUrlGenerator->removeWithdrawn(limit: self::LIMIT);
        $waiting = $this->registry->countWithdrawn();

        if ($removed > 0 || $waiting > 0) {
            $io->writeln(sprintf('%d image(s) removed, %d still waiting.', $removed, $waiting));
        }

        return 0 === $waiting ? Command::SUCCESS : Command::FAILURE;
    }
}
