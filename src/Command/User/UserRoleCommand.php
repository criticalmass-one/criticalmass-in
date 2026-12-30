<?php declare(strict_types=1);

namespace App\Command\User;

use App\Criticalmass\Profile\AccountFinder;
use App\Criticalmass\Profile\AccountLookupException;
use App\Criticalmass\Util\ConsoleText;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Vergibt oder entzieht eine Rolle.
 *
 * Eine Oberflaeche dafuer gibt es nicht. Wer Meldungen bearbeiten soll, braucht
 * ROLE_ADMIN — und Benutzernamen sind nicht eindeutig, deshalb geht der Befehl
 * ueber die Kontonummer oder die E-Mail-Adresse. Vor dem Speichern zeigt er das
 * Konto und fragt nach (nicht mit --no-interaction).
 */
#[AsCommand(
    name: 'criticalmass:user:role',
    description: 'Grant or revoke a role (e.g. ROLE_ADMIN) for a user given by id or email',
)]
class UserRoleCommand extends Command
{
    public function __construct(
        private readonly AccountFinder $accountFinder,
        private readonly ManagerRegistry $registry
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('user', InputArgument::REQUIRED, 'Kontonummer oder E-Mail-Adresse')
            ->addArgument('role', InputArgument::OPTIONAL, 'Rolle', 'ROLE_ADMIN')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Rolle entziehen statt vergeben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $identifier = (string) $input->getArgument('user');
        $role = strtoupper((string) $input->getArgument('role'));

        if (!str_starts_with($role, 'ROLE_') || 'ROLE_USER' === $role) {
            $io->error(sprintf('"%s" ist keine Rolle, die sich vergeben laesst.', $role));

            return Command::INVALID;
        }

        try {
            $user = $this->accountFinder->byIdOrEmail($identifier);
        } catch (AccountLookupException $exception) {
            $io->error(ConsoleText::plain($exception->getMessage()));

            return Command::FAILURE;
        }

        $question = sprintf(
            '%s (#%d, %s): %s %s?',
            ConsoleText::escaped($user->getUsername()),
            $user->getId(),
            ConsoleText::escaped($user->getEmail()),
            $role,
            $input->getOption('revoke') ? 'entziehen' : 'vergeben',
        );

        if ($input->isInteractive() && !$io->confirm($question, false)) {
            return Command::FAILURE;
        }

        // getRoles() fuegt ROLE_USER immer an; gespeichert wird nur, was darueber hinausgeht.
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_USER']));

        $roles = $input->getOption('revoke')
            ? array_values(array_diff($roles, [$role]))
            : array_values(array_unique([...$roles, $role]));

        $user->setRoles($roles);
        $this->registry->getManager()->flush();

        $io->success(sprintf(
            '%s (#%d, %s) hat jetzt: %s',
            ConsoleText::plain($user->getUsername()),
            $user->getId(),
            ConsoleText::plain($user->getEmail()),
            [] === $roles ? 'keine besonderen Rollen' : implode(', ', $roles)
        ));

        return Command::SUCCESS;
    }
}
