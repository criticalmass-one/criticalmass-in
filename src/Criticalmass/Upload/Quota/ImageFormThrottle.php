<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Quota;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Drossel und Tagesgrenze für Formulare, die neben anderen Feldern ein Bild annehmen
 * (Stadt, Vorschaubild einer Tour). Ohne Bild zählt das Absenden nicht.
 */
class ImageFormThrottle
{
    private const string FIELD = 'imageFile';

    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $uploadLimiter,
        private readonly UploadQuota $uploadQuota,
    ) {
    }

    /**
     * Nach handleRequest() und vor isValid() aufrufen. Bei einer Absage steht der Fehler am
     * Bildfeld, das Formular ist damit ungültig und die übrigen Eingaben bleiben stehen.
     */
    public function accept(FormInterface $form, ?UserInterface $user): bool
    {
        if (!$form->isSubmitted() || !$user instanceof User) {
            return true;
        }

        $field = $form->get(self::FIELD);
        $file = $field->get('file')->getData();

        if (!$file instanceof UploadedFile) {
            return true;
        }

        if (!$this->uploadLimiter->create('user-' . $user->getId())->consume()->isAccepted()) {
            $field->addError(new FormError('Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.'));

            return false;
        }

        // Ein abgelehntes Bild wird nicht gespeichert und zählt nicht zur Tagesmenge.
        if (!$form->isValid()) {
            return true;
        }

        $bytes = (int) $file->getSize();

        if ($this->uploadQuota->isExhausted($user, $bytes)) {
            $field->addError(new FormError(UploadQuota::MESSAGE_EXHAUSTED));

            return false;
        }

        $this->uploadQuota->record($user, $bytes);

        return true;
    }
}
