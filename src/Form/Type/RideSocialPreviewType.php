<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\TextParser\TextLength;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Vich\UploaderBundle\Form\Type\VichFileType;

class RideSocialPreviewType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('socialDescription', TextareaType::class, [
                'required' => false,
                'attr' => ['maxlength' => TextLength::DESCRIPTION],
            ])
            ->add('imageFile', VichFileType::class, [ // @TODO use VichImageType after getting liip filters working
                'required' => false,
                'allow_delete' => true,
                'delete_label' => 'Bild entfernen',
                'download_uri' => false,
            ]);
    }

    public function getName(): string
    {
        return 'ride_social';
    }
}
