<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\TextParser\TextLength;
use App\Entity\City;
use App\Entity\Region;
use App\Repository\RegionRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Vich\UploaderBundle\Form\Type\VichFileType;

class CityType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $city = $builder->getData();
        $currentRegion = $city instanceof City ? $city->getRegion() : null;

        $builder
            ->add('city',
                TextType::class, [
                    'required' => false
                ]
            )
            ->add('title',
                TextType::class, [
                    'required' => false
                ]
            )
            ->add('description',
                TextareaType::class, [
                    'required' => false,
                    'attr' => ['maxlength' => TextLength::DESCRIPTION]
                ]
            )
            ->add('longitude',
                HiddenType::class
            )
            ->add('latitude',
                HiddenType::class
            )
            ->add('region',
                EntityType::class,
                [
                    'class' => Region::class,
                    'query_builder' => static fn (RegionRepository $repository): QueryBuilder => $repository->createCityRegionQueryBuilder($currentRegion),
                    'group_by' => 'parent',
                    'placeholder' => null === $currentRegion ? 'Bitte auswählen' : null,
                    'constraints' => [new NotBlank(message: 'Bitte wähle die Region der Stadt aus.')],
                    'setter' => static function (City $city, ?Region $region): void {
                        if (null !== $region) {
                            $city->setRegion($region);
                        }
                    },
                ]
            )
            ->add('timezone',
                TimezoneType::class, [
                    'placeholder' => 'Bitte auswählen',
                    'constraints' => [new NotBlank(message: 'Bitte wähle die Zeitzone der Stadt aus.')],
                    // Eine neue Stadt traegt schon Europe/Berlin als Vorgabe. Vorausgewaehlt
                    // wuerde das bei Staedten anderswo unbemerkt gespeichert.
                    'getter' => static fn (City $city): ?string => null === $city->getId() ? null : $city->getTimezone(),
                    'setter' => static function (City $city, ?string $timezone): void {
                        if (null !== $timezone) {
                            $city->setTimezone($timezone);
                        }
                    },
                ]
            )
            ->add('punchLine',
                TextType::class, [
                    'required' => false
                ]
            )
            ->add('longDescription',
                TextareaType::class, [
                    'required' => false,
                    'attr' => ['maxlength' => TextLength::DESCRIPTION]
                ]
            )
            ->add('enableBoard',
                CheckboxType::class, [
                    'required' => false
                ]
            )
            ->add('imageFile',
                VichFileType::class, [
                    'required' => false,
                    'download_uri' => false,
                    'delete_label' => 'Bild entfernen',
                ]
            )
        ;
    }

    public function getName(): string
    {
        return 'city';
    }
}
