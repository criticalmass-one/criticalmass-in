<?php declare(strict_types=1);

namespace App\Command\User;

use App\Criticalmass\Profile\AccountFinder;
use App\Criticalmass\Profile\AccountLookupException;
use App\Criticalmass\Util\ConsoleText;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sperrt ein Konto oder hebt die Sperre auf. Verbundene Apps (OAuth2) verlieren mit der
 * Sperre den Zugriff und muessen spaeter neu verbunden werden. Beitraege, Tracks und
 * Fotos bleiben unveraendert.
 */
#[AsCommand(
    name: 'criticalmass:user:block',
    description: 'Block an account given by id or email, or lift the block',
)]
class UserBlockCommand extends Command
{
    public function __construct(
        private readonly AccountFinder $accountFinder,
        private readonly EntityManagerInterface $entityManager,
        private readonly CredentialsRevokerInterface $credentialsRevoker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('user', InputArgument::REQUIRED, 'Kontonummer oder E-Mail-Adresse')
            ->addOption('unblock', null, InputOption::VALUE_NONE, 'Sperre aufheben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $user = $this->accountFinder->byIdOrEmail((string) $input->getArgument('user'));
        } catch (AccountLookupException $exception) {
            $io->error(ConsoleText::plain($exception->getMessage()));

            return Command::FAILURE;
        }

        $unblock = (bool) $input->getOption('unblock');

        // Der Zeitpunkt der ersten Sperre bleibt stehen.
        $user->setBlockedAt($unblock ? null : ($user->getBlockedAt() ?? new \DateTimeImmutable()));
        $this->entityManager->flush();

        if (!$unblock) {
            $this->credentialsRevoker->revokeCredentialsForUser($user);
        }

        $io->success(sprintf('%s (#%d) ist %s.', ConsoleText::plain($user->getUsername()), $user->getId(), $unblock ? 'nicht mehr gesperrt' : 'gesperrt'));

        return Command::SUCCESS;
    }
}
