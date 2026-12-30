<?php declare(strict_types=1);

namespace App\Command\Photo;

use App\Criticalmass\Profile\AccountFinder;
use App\Criticalmass\Profile\AccountLookupException;
use App\Criticalmass\Util\ConsoleText;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Event\Photo\PhotoUpdatedEvent;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
    name: 'criticalmass:photos:timeshift',
    description: 'Timeshift photos',
)]
class PhotoTimeshiftCommand extends Command
{
    public function __construct(protected ManagerRegistry $registry, protected EventDispatcherInterface $eventDispatcher, private readonly AccountFinder $accountFinder)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'citySlug',
                InputArgument::REQUIRED,
                'Slug of the city'
            )
            ->addArgument(
                'rideIdentifier',
                InputArgument::REQUIRED,
                'Slug or date of the ride'
            )
            ->addArgument(
                'username',
                InputArgument::REQUIRED,
                'Id or username of the user'
            )
            ->addArgument(
                'dateInterval',
                InputArgument::REQUIRED,
                'Interval to shift'
            )
            ->addArgument(
                'direction',
                InputArgument::OPTIONAL,
                'Direction to shift',
                'add'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $interval = new \DateInterval($input->getArgument('dateInterval'));
        $modificationMethodName = $input->getArgument('direction');

        /** @var Ride $ride */
        $ride = $this->getRide($input->getArgument('citySlug'), $input->getArgument('rideIdentifier'));

        try {
            $user = $this->accountFinder->byIdOrUsername((string) $input->getArgument('username'));
        } catch (AccountLookupException $exception) {
            $output->writeln(sprintf('<error>%s</error>', ConsoleText::escaped($exception->getMessage())));

            return Command::FAILURE;
        }

        /** @var Track $track */
        $photos = $this->registry->getRepository(Photo::class)->findPhotosByUserAndRide($user, $ride);

        $entityManager = $this->registry->getManager();

        $progressBar = new ProgressBar($output, count($photos));

        $table = new Table($output);
        $table->setHeaders([
            'photoId',
            'dateTime',
            'latitude',
            'longitude',
            'location',
        ]);

        /** @var Photo $photo */
        foreach ($photos as $photo) {
            $dateTimeImmutable = \DateTimeImmutable::createFromMutable($photo->getExifCreationDate());
            $dateTimeImmutable = $dateTimeImmutable->$modificationMethodName($interval);
            $photo->setExifCreationDate(new \DateTime(sprintf('@%d', $dateTimeImmutable->getTimestamp())));

            $this->eventDispatcher->dispatch(new PhotoUpdatedEvent($photo, false), PhotoUpdatedEvent::NAME);

            $table->addRow([
                $photo->getId(),
                $photo->getExifCreationDate()->format('Y-m-d H:i:s'),
                $photo->getLatitude(),
                $photo->getLongitude(),
                ConsoleText::escaped($photo->getLocation()),
            ]);

            $progressBar->advance();
        }

        $progressBar->finish();
        $table->render();

        $entityManager->flush();

        return Command::SUCCESS;
    }

    protected function getRide(string $citySlug, string $rideIdentifier): ?Ride
    {
        $ride = $this->registry->getRepository(Ride::class)->findByCitySlugAndRideDate($citySlug, $rideIdentifier);

        if (!$ride) {
            $ride = $this->registry->getRepository(Ride::class)->findOneByCitySlugAndSlug($citySlug, $rideIdentifier);
        }

        return $ride;
    }
}
