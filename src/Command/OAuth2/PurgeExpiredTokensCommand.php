<?php declare(strict_types=1);

namespace App\Command\OAuth2;

use App\OAuth2\ExpiredTokenPurger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Housekeeping for the OAuth2 token tables, meant to run once a day.
 */
#[AsCommand(
    name: 'criticalmass:oauth2:purge-expired-tokens',
    description: 'Remove expired and revoked OAuth2 tokens and codes, keeping everything a valid refresh token still needs',
)]
class PurgeExpiredTokensCommand extends Command
{
    public function __construct(
        private readonly ExpiredTokenPurger $purger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be deleted without deleting anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $removed = $this->purger->purge($dryRun);

        (new SymfonyStyle($input, $output))->success(sprintf(
            '%s %d refresh token(s), %d access token(s) and %d authorization code(s).',
            $dryRun ? 'Would remove' : 'Removed',
            $removed['refreshTokens'],
            $removed['accessTokens'],
            $removed['codes'],
        ));

        return Command::SUCCESS;
    }
}
