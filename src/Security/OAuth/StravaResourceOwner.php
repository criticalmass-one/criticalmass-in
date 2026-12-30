<?php declare(strict_types=1);

namespace App\Security\OAuth;

use HWI\Bundle\OAuthBundle\OAuth\ResourceOwner\GenericOAuth2ResourceOwner;
use HWI\Bundle\OAuthBundle\OAuth\Response\UserResponseInterface;
use HWI\Bundle\OAuthBundle\Security\Core\Authentication\Token\OAuthToken;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Strava schickt die Kurzfassung des Athleten samt `id` schon mit dem Token
 * (https://developers.strava.com/docs/authentication/). Mehr braucht die
 * Anmeldung nicht. Die Abfrage von `/api/v3/athlete` gehoert dagegen zur Daten-API,
 * die Strava einer Anwendung sperren kann, waehrend die Anmeldung weiter geht; sie
 * bleibt nur fuer den Fall, dass der Athlet in der Antwort fehlt.
 *
 * Adressen und Felder entsprechen dem StravaResourceOwner des Bundles, der `final` ist.
 */
final class StravaResourceOwner extends GenericOAuth2ResourceOwner
{
    public const string TYPE = 'strava';

    /** @var array<string, string|list<string>> */
    protected array $paths = [
        'identifier' => 'id',
        'realname' => ['firstname', 'lastname'],
        'profilepicture' => 'profile_medium',
        'email' => 'email',
    ];

    /**
     * @param array<string, mixed> $accessToken
     * @param array<string, mixed> $extraParameters
     */
    public function getUserInformation(array $accessToken, array $extraParameters = []): UserResponseInterface
    {
        $athlete = $accessToken['athlete'] ?? null;

        if (!\is_array($athlete) || !isset($athlete['id'])) {
            return parent::getUserInformation($accessToken, $extraParameters);
        }

        $response = $this->getUserResponse();
        $response->setData($athlete);
        $response->setResourceOwner($this);
        $response->setOAuthToken(new OAuthToken($accessToken));

        return $response;
    }

    protected function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);

        $resolver->setDefaults([
            'authorization_url' => 'https://www.strava.com/oauth/authorize',
            'access_token_url' => 'https://www.strava.com/oauth/token',
            // Gilt nur ohne Angabe in hwi_oauth.yaml (STRAVA_API_BASE_URL).
            'infos_url' => 'https://www.strava.com/api/v3/athlete',
        ]);
    }
}
