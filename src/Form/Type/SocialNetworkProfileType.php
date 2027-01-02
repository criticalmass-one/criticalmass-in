<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\SocialNetwork\Network\NetworkInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\SocialNetwork\IdentifierPolicy;
use App\Criticalmass\SocialNetwork\ProfileWriteRefusal;
use App\Entity\SocialNetworkProfile;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class SocialNetworkProfileType extends AbstractType
{
    public function __construct(private NetworkManagerInterface $networkManager)
    {

    }

    protected function getNetworkList(): array
    {
        $list = [];

        /** @var NetworkInterface $network */
        foreach ($this->networkManager->getNetworkList() as $network) {
            $list[$network->getName()] = $network->getIdentifier();
        }

        return $list;
    }

    /**
     * Die Kennung eines Profils geht unveraendert an feeds (F10). Zulaessig ist,
     * was IdentifierPolicy erlaubt: eine http(s)-Adresse mit Hostnamen, ein
     * Mastodon-Handle oder (bei bluesky_profile) ein Bluesky-Handle. Eine Adresse
     * ohne Schema ("instagram.com/xyz") bekommt vorher https:// vorangestellt.
     *
     * Im Bearbeiten-Formular bleibt eine unveraenderte Kennung, wie sie ist, auch
     * wenn sie aelter als diese Regel ist: Sie ist bei feeds schon angemeldet, und
     * ein blosses Speichern darf sie weder umschreiben noch neu anmelden.
     *
     * @param \ArrayObject<string, string>|null $unchanged gefuellt vom Normalisierer
     * @return list<Constraint>
     */
    protected function identifierConstraints(?\ArrayObject $unchanged = null): array
    {
        return [
            new Assert\NotBlank(),
            new Assert\Length(max: 255),
            new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context) use ($unchanged): void {
                if (!is_string($value) || '' === $value) {
                    return;
                }

                if (null !== $unchanged && isset($unchanged['identifier']) && $unchanged['identifier'] === $value) {
                    return;
                }

                $root = $context->getRoot();
                $network = $root instanceof FormInterface && $root->has('network') ? $root->get('network')->getData() : null;

                if (!IdentifierPolicy::isAcceptable($value, is_string($network) ? $network : null)) {
                    $context->addViolation(ProfileWriteRefusal::Identifier->message());
                }
            }),
        ];
    }

    /**
     * @param \ArrayObject<string, string>|null $unchanged wird im Bearbeiten-Formular
     *        mit der alten Kennung gefuellt, wenn sie (bis auf Leerzeichen) gleich blieb
     */
    protected function addIdentifierNormalizer(FormBuilderInterface $builder, ?\ArrayObject $unchanged = null): void
    {
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($unchanged): void {
            $data = $event->getData();

            if (!is_array($data) || !isset($data['identifier']) || !is_string($data['identifier'])) {
                return;
            }

            $identifier = trim($data['identifier']);

            if (null !== $unchanged) {
                unset($unchanged['identifier']);
                $profile = $event->getForm()->getData();
                $original = $profile instanceof SocialNetworkProfile ? $profile->getIdentifier() : null;

                if (null !== $original && '' !== $identifier && trim($original) === $identifier) {
                    $unchanged['identifier'] = $original;
                    $data['identifier'] = $original;
                    $event->setData($data);

                    return;
                }
            }

            $network = isset($data['network']) && is_string($data['network']) ? $data['network'] : null;

            $data['identifier'] = IdentifierPolicy::normalize($identifier, $network);
            $event->setData($data);
        });
    }

    public function getName(): string
    {
        return 'social_network_profile';
    }
}
