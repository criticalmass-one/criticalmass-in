<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\Ride;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Eine hochgeladene Track-Datei auf der Prüfseite: Tour wählen und übernehmen, oder verwerfen.
 */
class TrackCandidateReviewType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<Ride> $rides */
        $rides = $options['rides'];

        if ([] !== $rides) {
            $builder
                ->add('ride', ChoiceType::class, [
                    'label' => 'Tour',
                    'choices' => $rides,
                    'choice_value' => static fn (?Ride $ride): string => (string) $ride?->getId(),
                    'choice_label' => static fn (Ride $ride): string => self::rideLabel($ride),
                    'placeholder' => false,
                    'attr' => ['class' => 'form-select-sm'],
                ])
                ->add('confirm', SubmitType::class, [
                    'label' => 'Übernehmen',
                    'attr' => ['class' => 'btn btn-success btn-sm'],
                ]);
        }

        $builder->add('reject', SubmitType::class, [
            'label' => 'Verwerfen',
            'attr' => ['class' => 'btn btn-outline-danger btn-sm'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setRequired('rides')
            ->setAllowedTypes('rides', 'array');
    }

    private static function rideLabel(Ride $ride): string
    {
        $timezone = $ride->getCity()?->getTimezone() ?: 'Europe/Berlin';
        $dateTime = $ride->getDateTime() ? \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone(new \DateTimeZone($timezone)) : null;

        return sprintf('%s — %s (%s Uhr)', $ride->getCity()?->getCity() ?? '?', $ride->getTitle(), $dateTime?->format('d.m. H:i') ?? '?');
    }
}
