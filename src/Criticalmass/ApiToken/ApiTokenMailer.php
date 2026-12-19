<?php declare(strict_types=1);

namespace App\Criticalmass\ApiToken;

use App\Entity\ApiToken;
use App\Notifier\ModerationNotification;
use App\Repository\UserRepository;
use App\Security\ApiToken\ApiScope;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mails rund um API-Tokens. Eine unzustellbare Mail bricht nichts ab.
 */
class ApiTokenMailer
{
    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly UserRepository $userRepository,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
        #[Autowire('%notification.mail.sender_address%')] private readonly string $senderAddress,
    ) {
    }

    public function requested(ApiToken $apiToken): void
    {
        $notification = new ModerationNotification(
            sprintf('API-Token beantragt: %s', $apiToken->getName()),
            'Ein API-Token wartet auf Freigabe',
            [
                sprintf('Konto: %s', (string) $apiToken->getUser()->getUsername()),
                sprintf('Gewünschte Rechte: %s', $this->labels($apiToken->getRequestedScopes())),
            ],
            $apiToken->getPurpose(),
            'Zur Freigabe',
            $this->urlGenerator->generate('caldera_criticalmass_moderation_api_tokens', [], UrlGeneratorInterface::ABSOLUTE_URL),
            $this->senderAddress,
        );

        foreach ($this->userRepository->findAdmins() as $administrator) {
            $this->send($notification, $administrator->getEmail());
        }
    }

    public function decided(ApiToken $apiToken): void
    {
        $granted = $apiToken->getGrantedScopes();

        $this->send(new ModerationNotification(
            sprintf('Dein API-Token „%s“', $apiToken->getName()),
            [] === $granted ? 'Dein API-Token wurde nicht freigegeben' : 'Dein API-Token wurde freigegeben',
            [] === $granted ? [] : [sprintf('Freigegebene Rechte: %s', $this->labels($granted))],
            null,
            'Zu deinen API-Tokens',
            $this->urlGenerator->generate('criticalmass_user_profile_api_token_list', [], UrlGeneratorInterface::ABSOLUTE_URL),
            $this->senderAddress,
        ), $apiToken->getUser()->getEmail());
    }

    /** @param list<ApiScope> $scopes */
    private function labels(array $scopes): string
    {
        return implode(', ', array_map(static fn (ApiScope $scope): string => $scope->label(), $scopes));
    }

    private function send(ModerationNotification $notification, ?string $address): void
    {
        if (null === $address || '' === $address) {
            return;
        }

        try {
            $this->notifier->send($notification, new Recipient($address));
        } catch (\Throwable $exception) {
            $this->logger->error('API token mail could not be sent.', ['exception' => $exception]);
        }
    }
}
