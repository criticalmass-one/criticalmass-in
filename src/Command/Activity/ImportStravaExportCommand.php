<?php declare(strict_types=1);

namespace App\Command\Activity;

use App\Criticalmass\Activity\ActivityImporter;
use App\Criticalmass\Activity\ActivityImportResult;
use App\Criticalmass\Activity\ActivityMetadata;
use App\Criticalmass\Activity\StravaExport\StravaExportReader;
use App\Criticalmass\Profile\AccountFinder;
use App\Criticalmass\Profile\AccountLookupException;
use App\Criticalmass\Util\ConsoleText;
use App\Entity\Activity;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Liest einen entpackten Strava-Kontoexport als Aktivitäten eines Nutzers ein.
 *
 * Für Bestände, die kein Browser hochlädt (fünfstellige Dateizahl, mehrere Gigabyte).
 * Gefahrlos wiederholbar: Eine Datei, die der Nutzer schon hat, wird übersprungen —
 * ein abgebrochener Lauf setzt also einfach fort.
 */
#[AsCommand(name: 'criticalmass:activities:import-strava-export', description: 'Liest einen entpackten Strava-Export als Aktivitäten eines Nutzers ein')]
class ImportStravaExportCommand extends Command
{
    private const int BATCH_SIZE = 25;

    public function __construct(
        private readonly StravaExportReader $reader,
        private readonly ActivityImporter $importer,
        private readonly UserRepository $userRepository,
        private readonly AccountFinder $accountFinder,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('user', InputArgument::REQUIRED, 'Kontonummer oder E-Mail-Adresse')
            ->addArgument('directory', InputArgument::REQUIRED, 'Entpackter Export mit activities.csv und dem Ordner activities/')
            ->addOption('timezone', null, InputOption::VALUE_REQUIRED, 'Zeitzone, in der die Tage zählen', 'Europe/Berlin')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele neue Aktivitäten anlegen')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur zählen, was der Export enthält');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $identifier = (string) $input->getArgument('user');
        $directory = (string) $input->getArgument('directory');
        $timezone = (string) $input->getOption('timezone');
        $limit = null !== $input->getOption('limit') ? (int) $input->getOption('limit') : null;
        $dryRun = (bool) $input->getOption('dry-run');

        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $io->error(sprintf('„%s“ ist keine Zeitzone.', $timezone));

            return Command::INVALID;
        }

        try {
            $user = $this->accountFinder->byIdOrEmail($identifier);
        } catch (AccountLookupException $exception) {
            $io->error(ConsoleText::plain($exception->getMessage()));

            return Command::FAILURE;
        }

        $userId = (int) $user->getId();
        $counts = ['Zeilen' => 0, 'ohne Datei' => 0, 'angelegt' => 0, 'schon vorhanden' => 0, 'abgelehnt' => 0];
        $rejections = [];
        $pending = 0;

        try {
            foreach ($this->reader->read($directory) as $entry) {
                ++$counts['Zeilen'];

                if (null === $entry->filePath) {
                    ++$counts['ohne Datei'];

                    continue;
                }

                if ($dryRun) {
                    continue;
                }

                $result = $this->importer->import($user, $entry->filePath, basename($entry->filePath), new ActivityMetadata(
                    Activity::SOURCE_STRAVA_EXPORT,
                    $entry->activityId,
                    $entry->title,
                    $entry->sport,
                    $timezone,
                    $entry->window,
                    $entry->numbers,
                ));

                match ($result->status) {
                    ActivityImportResult::CREATED => ++$counts['angelegt'],
                    ActivityImportResult::DUPLICATE => ++$counts['schon vorhanden'],
                    default => ++$counts['abgelehnt'],
                };

                if (ActivityImportResult::REJECTED === $result->status) {
                    $rejections[] = ConsoleText::escaped(sprintf('%s: %s', basename($entry->filePath), $result->reason));
                }

                if (ActivityImportResult::CREATED === $result->status && ++$pending >= self::BATCH_SIZE) {
                    $pending = 0;
                    $this->entityManager->flush();
                    $this->entityManager->clear();
                    $user = $this->userRepository->find($userId);
                    $io->writeln(sprintf('%d angelegt, %d schon vorhanden, %d abgelehnt', $counts['angelegt'], $counts['schon vorhanden'], $counts['abgelehnt']));
                }

                if (null !== $limit && $counts['angelegt'] >= $limit) {
                    break;
                }
            }
        } catch (\RuntimeException $exception) {
            $this->entityManager->flush();
            $io->error(ConsoleText::plain($exception->getMessage()));

            return Command::FAILURE;
        }

        $this->entityManager->flush();

        $io->table(array_keys($counts), [array_values($counts)]);

        if ([] !== $rejections) {
            $io->section('Abgelehnt');
            $io->listing(array_slice($rejections, 0, 200));
        }

        return Command::SUCCESS;
    }
}
