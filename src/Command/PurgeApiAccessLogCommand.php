<?php declare(strict_types=1);

namespace App\Command;

use App\Repository\ApiAccessLogRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loescht Einzelzugriffe aus dem API-Protokoll; die Tagessummen bleiben.
 */
#[AsCommand(
    name: 'criticalmass:api:purge-access-log',
    description: 'Delete single API access log entries older than the given number of days',
)]
class PurgeApiAccessLogCommand extends Command
{
    private const string DEFAULT_DAYS = '30';

    public function __construct(
        private readonly ApiAccessLogRepository $accessLogRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Maximum age in days', self::DEFAULT_DAYS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = max(1, (int) $input->getOption('days'));
        $deleted = $this->accessLogRepository->deleteOlderThan(new \DateTimeImmutable(sprintf('-%d days', $days)));

        (new SymfonyStyle($input, $output))->success(sprintf('Deleted %d entries.', $deleted));

        return Command::SUCCESS;
    }
}
