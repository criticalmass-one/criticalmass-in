<?php declare(strict_types=1);

namespace App\Command\Moderation;

use App\Repository\PostReportRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Leert die Mailadressen, die Gaeste beim Melden eines Beitrags angegeben haben,
 * 30 Tage nach der Entscheidung. Offene Meldungen behalten ihre Adresse, sonst
 * kaeme die Entscheidung nicht an. Die Meldungen selbst bleiben stehen.
 */
#[AsCommand(
    name: 'criticalmass:post-reports:clear-reporter-emails',
    description: 'Clear the guest email addresses of post reports decided more than 30 days ago',
)]
class ClearReporterEmailsCommand extends Command
{
    public const int RETENTION_DAYS = 30;

    public function __construct(
        private readonly PostReportRepository $reportRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the addresses, do not change anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $decidedBefore = new \DateTime(sprintf('-%d days', self::RETENTION_DAYS));

        if ($input->getOption('dry-run')) {
            $io->success(sprintf('Would clear %d email address(es).', $this->reportRepository->countReporterEmailsDecidedBefore($decidedBefore)));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Cleared %d email address(es).', $this->reportRepository->clearReporterEmailsDecidedBefore($decidedBefore)));

        return Command::SUCCESS;
    }
}
