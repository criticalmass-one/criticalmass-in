<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\SocialNetwork\Network\NetworkInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\Util\SafeUrl;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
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
     * Die Kennung eines Profils ist im Webformular eine vollstaendige http(s)-Adresse
     * mit oeffentlichem Hostnamen. Sie geht unveraendert an feeds, das sie abruft;
     * eine IP-Adresse, "localhost" oder ein Name ohne Punkt waere dort ein Weg ins
     * interne Netz (F10). Eine Adresse ohne Schema ("instagram.com/xyz") bekommt
     * vorher https:// vorangestellt, damit gewoehnliche Eingaben durchgehen.
     *
     * @return list<Constraint>
     */
    protected function identifierConstraints(): array
    {
        return [
            new Assert\NotBlank(),
            new Assert\Length(max: 255),
            new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context): void {
                if (!is_string($value) || '' === $value) {
                    return;
                }

                if (!self::isPublicHttpUrl($value)) {
                    $context->addViolation('Bitte gib eine vollständige Adresse an, zum Beispiel https://www.instagram.com/criticalmass.');
                }
            }),
        ];
    }

    public static function isPublicHttpUrl(string $url): bool
    {
        if (!SafeUrl::isSafe($url) || 1 === preg_match('/\s/u', $url)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || '' === $host) {
            return false;
        }

        $host = rtrim(strtolower($host), '.');

        if (str_starts_with($host, '[') || false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (!str_contains($host, '.') || 'localhost' === $host || str_ends_with($host, '.localhost')) {
            return false;
        }

        // Nur Zahlen (dezimal, oktal, hex) zwischen den Punkten waeren eine
        // verkappte IPv4-Adresse wie "127.1" oder "0x7f.1".
        return 1 !== preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/i', $host);
    }

    protected function addIdentifierNormalizer(FormBuilderInterface $builder): void
    {
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();

            if (!is_array($data) || !isset($data['identifier']) || !is_string($data['identifier'])) {
                return;
            }

            $identifier = trim($data['identifier']);

            if (1 === preg_match('#^(www\.)?[a-z0-9-]+(\.[a-z0-9-]+)+(/\S*)?$#i', $identifier)) {
                $identifier = 'https://' . $identifier;
            }

            $data['identifier'] = $identifier;
            $event->setData($data);
        });
    }

    public function getName(): string
    {
        return 'social_network_profile';
    }
}
