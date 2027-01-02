<?php declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Criticalmass\ProfilePhotoGenerator\ProfilePhotoGeneratorInterface;
use App\Criticalmass\Util\ConsoleText;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'criticalmass:profile-photo:generate',
    description: 'Generate profile photos',
)]
class GenerateProfilePhotosCommand extends Command
{
    public function __construct(protected ManagerRegistry $registry, protected ProfilePhotoGeneratorInterface $profilePhotoGenerator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('overwrite', null,InputOption::VALUE_NONE)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $overwrite = $input->getOption('overwrite');
        $limit = $input->getOption('limit');

        $userList = $this->findUsers($overwrite);

        if (0 === count($userList)) {
            $output->writeln(sprintf('<info>%s</info>', 'All profile photos are up to date'));

            return Command::SUCCESS;
        }

        $progress = new ProgressBar($output, count($userList));
        $table = new Table($output);

        $formerFilenames = [];

        /** @var User $user */
        foreach ($userList as $user) {
            $formerFilenames[] = $user->getImageName();
            $filename = $this->profilePhotoGenerator->setUser($user)->generate();

            $table->addRow([ConsoleText::escaped($user->getUsername()), $filename]);
            $progress->advance();

            if ($limit && $progress->getProgress() >= $limit) {
                break;
            }
        }

        $this->registry->getManager()->flush();

        foreach (array_filter($formerFilenames) as $formerFilename) {
            $this->profilePhotoGenerator->discard($formerFilename);
        }

        $progress->finish();
        $table->render();

        return Command::SUCCESS;
    }

    protected function findUsers(bool $all = false): array
    {
        if ($all) {
            // Ein selbst hochgeladenes Foto ersetzt der Generator nie.
            return $this->registry->getRepository(User::class)->findBy(['ownProfilePhoto' => false]);
        } else {
            return $this->registry->getRepository(User::class)->findWithoutProfilePhoto();
        }
    }
}
