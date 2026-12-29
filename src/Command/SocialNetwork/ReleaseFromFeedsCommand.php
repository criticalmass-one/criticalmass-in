<?php declare(strict_types=1);

namespace App\Command\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\Repository\SocialNetworkProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Holt das Loesen bei feeds nach, wenn es beim Abschalten eines Profils
 * gescheitert ist. Solche Profile behalten ihre Feeds-ID.
 */
#[AsCommand(
    name: 'criticalmass:social-network:release-from-feeds',
    description: 'Release disabled social network profiles that are still linked to the Feeds API',
)]
class ReleaseFromFeedsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SocialNetworkProfileRepository $profileRepository,
        private readonly FeedsProfileReleaser $feedsProfileReleaser,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be done');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $failed = 0;

        foreach ($this->profileRepository->findDisabledWithFeedsProfileId() as $profile) {
            $label = sprintf('Profile #%d (feeds_profile_id=%d)', $profile->getId(), $profile->getFeedsProfileId());

            if ($input->getOption('dry-run')) {
                $io->writeln('Would release ' . $label);

                continue;
            }

            $this->feedsProfileReleaser->disable($profile);
            $this->entityManager->flush();

            if (null === $profile->getFeedsProfileId()) {
                $io->writeln('Released ' . $label);
            } else {
                $io->writeln('Failed ' . $label);
                ++$failed;
            }
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
