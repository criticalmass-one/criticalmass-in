<?php declare(strict_types=1);

namespace App\Command\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Entity\SocialNetworkProfile;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'criticalmass:social-network:migrate-to-feeds',
    description: 'Migrate existing social network profiles to the Feeds API',
)]
class MigrateToFeedsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FeedsApiClientInterface $feedsApiClient,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be done')
            ->addOption('id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these profile ids; approves profiles created by non-admin accounts (asks for each one)');
    }

    /**
     * Profile, die ein gewoehnliches Konto angelegt hat, gehen nie im Sammellauf an
     * feeds (F10): Jedes kostet bei Bright Data, die Kennung ist frei waehlbar, und
     * der Lauf gehoert zum Anlegen jeder neuen Stadt. Sie brauchen eine
     * Einzelfreigabe per --id, die der Befehl unmittelbar vor dem Anlegen mit der
     * dann gueltigen Kennung bestaetigen laesst. Ohne Ersteller (per SQL oder per
     * Dienst-Token angelegt) oder von der Administration angelegt laeuft es wie bisher.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        /** @var list<string> $idOption */
        $idOption = $input->getOption('id');
        $approvedIds = [];

        foreach ($idOption as $value) {
            foreach (explode(',', $value) as $id) {
                if ('' === trim($id)) {
                    continue;
                }

                if (!ctype_digit(trim($id))) {
                    $io->error(sprintf('Invalid profile id "%s"', $id));

                    return Command::INVALID;
                }

                $approvedIds[] = (int) trim($id);
            }
        }

        $criteria = ['enabled' => true];

        if ([] !== $approvedIds) {
            $criteria['id'] = $approvedIds;
        }

        $profiles = $this->entityManager->getRepository(SocialNetworkProfile::class)->findBy($criteria, ['id' => 'ASC']);

        $io->info(sprintf('Found %d enabled profiles to migrate', count($profiles)));

        $success = 0;
        $skipped = 0;
        $failed = 0;
        $awaitingApproval = 0;

        foreach ($profiles as $profile) {
            if ($profile->getFeedsProfileId()) {
                $io->note(sprintf('Profile #%d (%s) already has feeds_profile_id=%d, skipping', $profile->getId(), $profile->getIdentifier(), $profile->getFeedsProfileId()));
                $skipped++;
                continue;
            }

            if (!$profile->getIdentifier() || !$profile->getNetwork()) {
                $io->warning(sprintf('Profile #%d has no identifier or network, skipping', $profile->getId()));
                $skipped++;
                continue;
            }

            $creator = $profile->getCreatedBy();
            $needsApproval = null !== $creator && !$creator->hasRole('ROLE_ADMIN');
            $description = sprintf('#%d: %s (%s), created by %s', $profile->getId(), $profile->getIdentifier(), $profile->getNetwork(), $creator?->getUsername() ?? 'unknown');

            if ($needsApproval && !\in_array($profile->getId(), $approvedIds, true)) {
                $io->note(sprintf('Awaiting approval, created by a non-admin account (approve with --id=%d): %s', $profile->getId(), $description));
                $awaitingApproval++;
                continue;
            }

            if ($dryRun) {
                $io->info(sprintf('Would create feeds profile for %s%s', $description, $needsApproval ? ' [asks for confirmation]' : ''));
                $success++;
                continue;
            }

            // Die Bestaetigung zeigt die Kennung, wie sie jetzt in der Datenbank steht,
            // nicht wie sie im Probelauf stand. Ohne Terminal (--no-interaction) gilt nein.
            if ($needsApproval && !$io->confirm(sprintf('Register %s at feeds?', $description), false)) {
                $io->note(sprintf('Not approved: profile #%d', $profile->getId()));
                $skipped++;
                continue;
            }

            try {
                $feedsProfile = $this->feedsApiClient->createProfile(
                    $profile->getIdentifier(),
                    $profile->getNetwork(),
                );

                $profile->setFeedsProfileId($feedsProfile->getId());
                $this->entityManager->flush();

                $io->success(sprintf('Profile %s -> feeds_profile_id=%d', $description, $feedsProfile->getId()));
                $success++;
            } catch (\Exception $e) {
                $io->error(sprintf('Failed for profile #%d (%s): %s', $profile->getId(), $profile->getIdentifier(), $e->getMessage()));
                $failed++;
            }
        }

        $io->section('Summary');
        $io->listing([
            sprintf('Success: %d', $success),
            sprintf('Skipped: %d', $skipped),
            sprintf('Failed: %d', $failed),
            sprintf('Awaiting approval: %d', $awaitingApproval),
        ]);

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
