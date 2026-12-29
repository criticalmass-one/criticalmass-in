<?php declare(strict_types=1);

namespace App\Command;

use App\Criticalmass\Imagine\Rendition\ReplacedImageRenditions;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Raeumt einmalig die Fassungen von Profilfotos weg, die vor dem
 * ReplacedImageListener ersetzt wurden. Sieht nur in die Verzeichnisse der
 * Profilfoto-Filter; Fotos, Stadt- und Tourbilder bleiben unberuehrt.
 *
 * Ohne --force wird nur gezaehlt.
 */
#[AsCommand(
    name: 'criticalmass:profile-photo:remove-replaced-renditions',
    description: 'Remove renditions of profile photos that no user has any more',
)]
class RemoveReplacedProfilePhotoRenditionsCommand extends Command
{
    public function __construct(
        private readonly ReplacedImageRenditions $renditions,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $projectDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Remove the files instead of only counting them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $names = $this->replacedNames();

        if (!$input->getOption('force')) {
            foreach ($names as $name) {
                $output->writeln($name, OutputInterface::VERBOSITY_VERBOSE);
            }

            $io->success(sprintf('%d replaced profile photos have renditions, nothing removed.', count($names)));

            return Command::SUCCESS;
        }

        $removed = 0;

        foreach ($names as $name) {
            if ($this->renditions->remove(User::class, $name)) {
                ++$removed;
            }
        }

        $io->success(sprintf('Removed the renditions of %d replaced profile photos.', $removed));

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function replacedNames(): array
    {
        $names = [];

        foreach ($this->renditions->filtersOf(User::class) as $filter) {
            $directory = sprintf('%s/public/media/cache/%s', $this->projectDirectory, $filter);

            if (!is_dir($directory)) {
                continue;
            }

            foreach (new \DirectoryIterator($directory) as $file) {
                if ($file->isFile() && !$file->isLink()) {
                    $names[] = $file->getFilename();
                }
            }
        }

        $current = $this->entityManager
            ->createQuery(sprintf('SELECT u.imageName FROM %s u WHERE u.imageName IS NOT NULL', User::class))
            ->getSingleColumnResult();

        return array_values(array_diff(array_unique($names), $current));
    }
}
