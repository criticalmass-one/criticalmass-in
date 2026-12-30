<?php declare(strict_types=1);

namespace App\Command\Photo;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Imagine\Rendition\RenditionFileStatus;
use App\Criticalmass\Imagine\Rendition\RenditionFileStripper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Entfernt die Metadaten aus vorhandenen Bildfassungen aller Filter. Neue
 * Fassungen entstehen schon ohne (StripMetadataPostProcessor).
 *
 * Es wird nichts geloescht und nichts neu kodiert (RenditionFileStripper).
 * Beliebig oft wiederholbar: Eine bereinigte Datei wird nur gelesen.
 *
 * Die Ausgabe nennt Dateinamen und Zahlen, nie Werte aus den Metadaten.
 */
#[AsCommand(
    name: 'criticalmass:renditions:strip-metadata',
    description: 'Remove metadata from existing image renditions without re-encoding them',
)]
class StripRenditionMetadataCommand extends Command
{
    private const string GALLERY_FILTER_PREFIX = 'gallery_photo_';

    public function __construct(
        private readonly RenditionFileStripper $fileStripper,
        private readonly PublicPhotoImages $publicPhotoImages,
        private readonly HiddenPhotoCache $hiddenPhotoCache,
        private readonly string $projectDirectory,
        private readonly string $hiddenPhotoDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count, change nothing')
            ->addOption('filter', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this filter directory (repeatable)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        /** @var list<string> $onlyFilters */
        $onlyFilters = $input->getOption('filter');

        // Das private Verzeichnis zuerst: Was waehrenddessen eingeblendet wird,
        // liegt danach im oeffentlichen und kommt dort noch an die Reihe.
        $roots = [
            'private' => rtrim($this->hiddenPhotoDirectory, '/') . '/media/cache',
            'public' => $this->projectDirectory . '/public/media/cache',
        ];

        $rows = [];
        $total = self::emptyCounts();
        $failures = [];
        /** @var list<string> $unreadable Verzeichnisse, deren Inhalt niemand geprueft hat */
        $unreadable = [];
        $directories = array_map(static function (string $root) use (&$unreadable): array {
            return self::directories($root, $unreadable);
        }, $roots);
        $unknownFilters = array_diff($onlyFilters, ...array_values($directories));

        // Ein Tippfehler saehe sonst aus wie ein sauberer Bestand.
        if ([] !== $unknownFilters && [] === $unreadable) {
            $io->error(sprintf('No renditions of this filter: %s', implode(', ', $unknownFilters)));

            return Command::INVALID;
        }

        foreach ($roots as $label => $root) {
            foreach ($directories[$label] as $filter) {
                if ([] !== $onlyFilters && !\in_array($filter, $onlyFilters, true)) {
                    continue;
                }

                $counts = self::emptyCounts();

                foreach (self::files($root . '/' . $filter, $unreadable) as $file) {
                    $name = substr($file, \strlen($root . '/' . $filter) + 1);

                    if (is_link($file)) {
                        ++$counts['links'];

                        continue;
                    }

                    // Nur fuer oeffentliche Galerie-Fassungen von Belang, siehe concealIfHiddenMeanwhile().
                    $watch = !$dryRun && 'public' === $label && str_starts_with($filter, self::GALLERY_FILTER_PREFIX) && !str_contains($name, '/');
                    $wasPublic = $watch && $this->publicPhotoImages->contains($name, $filter);
                    $result = $this->fileStripper->strip($file, $dryRun);
                    ++$counts['files'];

                    switch ($result->status) {
                        case RenditionFileStatus::Clean:
                            break;
                        case RenditionFileStatus::Stripped:
                            ++$counts['stripped'];
                            $counts['location'] += (int) $result->hadLocation;
                            $counts['bytes'] += $result->savedBytes;
                            $io->writeln(sprintf('%s/%s/%s', $label, $filter, $name), OutputInterface::VERBOSITY_VERBOSE);

                            if ($wasPublic) {
                                $this->concealIfHiddenMeanwhile($filter, $name);
                            }

                            break;
                        case RenditionFileStatus::Changed:
                            ++$counts['changed'];
                            break;
                        case RenditionFileStatus::Failed:
                            ++$counts['failed'];
                            $failures[] = sprintf('%s/%s/%s: %s', $label, $filter, $name, $result->reason);
                            break;
                    }
                }

                $rows[] = [$label, $filter, ...array_values($counts)];

                foreach ($counts as $key => $value) {
                    $total[$key] += $value;
                }
            }
        }

        $io->table(
            ['', 'filter', 'files', $dryRun ? 'with metadata' : 'stripped', 'of these with location', 'bytes', 'changed meanwhile', 'links skipped', 'failed'],
            [...$rows, ['total', '', ...array_values($total)]],
        );

        if ([] !== $failures) {
            $io->section('Left unchanged');
            $io->listing($failures);
        }

        if ($total['changed'] > 0) {
            $io->note('Some files were replaced or moved during the run. Run the command again.');
        }

        if ([] !== $unreadable) {
            $io->section('Directories that could not be read');
            $io->listing($unreadable);
        }

        if ($total['failed'] > 0 || [] !== $unreadable) {
            $io->error(sprintf('%d files could not be processed and are unchanged, %d directories could not be read.', $total['failed'], \count($unreadable)));

            return Command::FAILURE;
        }

        $io->success($dryRun
            ? sprintf('%d of %d files carry metadata, nothing changed.', $total['stripped'], $total['files'])
            : sprintf('Removed the metadata of %d of %d files.', $total['stripped'], $total['files']));

        return Command::SUCCESS;
    }

    /**
     * Wird ein Foto genau zwischen der letzten Pruefung der Datei und dem
     * rename() ausgeblendet, laege seine Fassung danach wieder oeffentlich.
     * Dann wandert sie, wie im PhotoVisibilityCacheResolver, sofort ins private
     * Verzeichnis.
     */
    private function concealIfHiddenMeanwhile(string $filter, string $name): void
    {
        if (!$this->publicPhotoImages->contains($name, $filter)) {
            $this->hiddenPhotoCache->concealRendition($filter, $name);
        }
    }

    /**
     * @return array{files: int, stripped: int, location: int, bytes: int, changed: int, links: int, failed: int}
     */
    private static function emptyCounts(): array
    {
        return ['files' => 0, 'stripped' => 0, 'location' => 0, 'bytes' => 0, 'changed' => 0, 'links' => 0, 'failed' => 0];
    }

    /**
     * Alle Filterverzeichnisse auf der Platte, auch die frueherer Filter: Der
     * Webserver liefert sie weiter aus.
     *
     * @param list<string> $unreadable
     *
     * @return list<string>
     */
    private static function directories(string $root, array &$unreadable): array
    {
        return array_values(array_filter(self::entries($root, $unreadable), static fn (string $entry): bool => is_dir($root . '/' . $entry)));
    }

    /**
     * Unterverzeichnisse entstehen durch Laufzeitfilter (rc/…). Die Namen werden
     * je Verzeichnis vorab gelesen, damit ersetzte Dateien nicht doppelt kommen.
     *
     * @param list<string> $unreadable
     *
     * @return iterable<string>
     */
    private static function files(string $directory, array &$unreadable): iterable
    {
        foreach (self::entries($directory, $unreadable) as $entry) {
            $path = $directory . '/' . $entry;

            if (is_dir($path) && !is_link($path)) {
                yield from self::files($path, $unreadable);
            } else {
                yield $path;
            }
        }
    }

    /**
     * @param list<string> $unreadable
     *
     * @return list<string> ohne Punktdateien
     */
    private static function entries(string $directory, array &$unreadable): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $entries = @scandir($directory);

        // Lesbar, aber ohne Durchgangsrecht: Die Namen kommen, die Dateien nicht.
        if (false === $entries || !is_executable($directory)) {
            $unreadable[] = $directory;

            return [];
        }

        return array_values(array_filter(
            $entries,
            static fn (string $entry): bool => !str_starts_with($entry, '.'),
        ));
    }
}
