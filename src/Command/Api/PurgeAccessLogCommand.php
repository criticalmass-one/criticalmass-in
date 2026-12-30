<?php declare(strict_types=1);

namespace App\Command\Api;

use App\Repository\ApiAccessLogRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loescht alte Zeilen aus dem Zugriffsprotokoll der API-Tokens (api_access_log). Die
 * Tageszaehler (api_access_daily) bleiben.
 *
 * Die Frist hat bewusst keine Vorgabe: Die Datenschutzerklaerung nennt keine. Wer
 * den Befehl einplant, traegt dieselbe Zahl dort ein.
 */
#[AsCommand(
    name: 'criticalmass:api:purge-access-log',
    description: 'Delete entries of the API token access log older than the given number of days',
)]
class PurgeAccessLogCommand extends Command
{
    public function __construct(
        private readonly ApiAccessLogRepository $accessLogRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Keep the entries of this many days (required)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the entries, do not delete anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = filter_var($input->getOption('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);

        if (false === $days) {
            $io->error('Please pass --days with a number between 1 and 3650.');

            return Command::INVALID;
        }

        $before = new \DateTimeImmutable(sprintf('-%d days', $days));

        if ($input->getOption('dry-run')) {
            $io->success(sprintf('Would delete %d entries.', $this->accessLogRepository->countBefore($before)));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Deleted %d entries.', $this->accessLogRepository->deleteBefore($before)));

        return Command::SUCCESS;
    }
}
