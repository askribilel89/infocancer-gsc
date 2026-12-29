<?php

namespace App\Service\Google;

use App\Entity\GscConnection;
use App\Repository\GscConnectionRepository;
use App\Service\Ssl\CaBundlePath;
use Doctrine\ORM\EntityManagerInterface;
use Google\Client as GoogleClient;
use Google\Service\Oauth2;
use Google\Service\SearchConsole;
use GuzzleHttp\Client as GuzzleClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class GoogleOAuthService
{
    public const SCOPE_WEBMASTERS_READONLY = 'https://www.googleapis.com/auth/webmasters.readonly';
    public const SCOPE_USERINFO_EMAIL = 'https://www.googleapis.com/auth/userinfo.email';

    public function __construct(
        #[Autowire('%env(GOOGLE_CLIENT_ID)%')]
        private readonly string $clientId,
        #[Autowire('%env(GOOGLE_CLIENT_SECRET)%')]
        private readonly string $clientSecret,
        #[Autowire('%env(GOOGLE_REDIRECT_URI)%')]
        private readonly string $redirectUri,
        private readonly GscConnectionRepository $connectionRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function isConfigured(): bool
    {
        return '' !== $this->clientId
            && 'replace-me' !== $this->clientId
            && '' !== $this->clientSecret
            && 'replace-me' !== $this->clientSecret;
    }

    public function createClient(): GoogleClient
    {
        $client = new GoogleClient();
        $client->setClientId($this->clientId);
        $client->setClientSecret($this->clientSecret);
        $client->setRedirectUri($this->redirectUri);
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setIncludeGrantedScopes(true);
        $client->setScopes([
            self::SCOPE_WEBMASTERS_READONLY,
            self::SCOPE_USERINFO_EMAIL,
        ]);

        // WAMP/Windows : force le bundle CA (évite cURL error 60).
        $ca = CaBundlePath::resolve();
        if (null !== $ca) {
            $client->setHttpClient(new GuzzleClient([
                'verify' => $ca,
                'timeout' => 30,
            ]));
        }

        return $client;
    }

    public function getAuthorizationUrl(string $state): string
    {
        $client = $this->createClient();
        $client->setState($state);

        return $client->createAuthUrl();
    }

    public function handleCallback(string $code): GscConnection
    {
        $client = $this->createClient();
        $token = $client->fetchAccessTokenWithAuthCode($code);

        if (isset($token['error'])) {
            throw new \RuntimeException(sprintf(
                'Erreur OAuth Google : %s',
                $token['error_description'] ?? $token['error']
            ));
        }

        $client->setAccessToken($token);

        $email = null;
        try {
            $oauth2 = new Oauth2($client);
            $email = $oauth2->userinfo->get()->getEmail();
        } catch (\Throwable) {
            // Email is optional for GSC sync.
        }

        $connection = $this->connectionRepository->findLatest() ?? new GscConnection();

        // Nouveau consentement : on remplace le token (ne pas réutiliser un ancien refresh limité).
        $connection->setAccessToken(json_encode($client->getAccessToken(), \JSON_THROW_ON_ERROR));
        if (!empty($token['refresh_token'])) {
            $connection->setRefreshToken($token['refresh_token']);
        } elseif (!empty($client->getRefreshToken())) {
            $connection->setRefreshToken($client->getRefreshToken());
        }

        $connection->setTokenExpiresAt(
            isset($token['created'], $token['expires_in'])
                ? (new \DateTimeImmutable('@'.$token['created']))->modify('+'.((int) $token['expires_in']).' seconds')
                : null
        );

        $grantedScopes = trim((string) ($token['scope'] ?? ''));
        $connection->setScopes('' !== $grantedScopes ? $grantedScopes : implode(' ', [
            self::SCOPE_WEBMASTERS_READONLY,
            self::SCOPE_USERINFO_EMAIL,
        ]));

        if (null !== $email) {
            $connection->setGoogleAccountEmail($email);
        }

        $this->entityManager->persist($connection);
        $this->entityManager->flush();

        return $connection;
    }

    public function getAuthenticatedClient(?GscConnection $connection = null): GoogleClient
    {
        $connection ??= $this->connectionRepository->findLatest();
        if (null === $connection) {
            throw new \RuntimeException('Aucun compte Google connecté. Lancez d’abord la connexion OAuth.');
        }

        $client = $this->createClient();
        $accessToken = json_decode($connection->getAccessToken(), true, 512, \JSON_THROW_ON_ERROR);
        $client->setAccessToken($accessToken);

        if ($client->isAccessTokenExpired()) {
            $refreshToken = $connection->getRefreshToken() ?: ($accessToken['refresh_token'] ?? null);
            if (!$refreshToken) {
                throw new \RuntimeException('Refresh token manquant. Reconnectez le compte Google.');
            }

            $newToken = $client->fetchAccessTokenWithRefreshToken($refreshToken);
            if (isset($newToken['error'])) {
                throw new \RuntimeException(sprintf(
                    'Impossible de rafraîchir le token Google : %s',
                    $newToken['error_description'] ?? $newToken['error']
                ));
            }

            $merged = array_merge($accessToken, $newToken);
            if (empty($merged['refresh_token'])) {
                $merged['refresh_token'] = $refreshToken;
            }
            $client->setAccessToken($merged);

            $connection->setAccessToken(json_encode($merged, \JSON_THROW_ON_ERROR));
            $connection->setRefreshToken($merged['refresh_token']);
            $connection->setTokenExpiresAt(
                isset($merged['created'], $merged['expires_in'])
                    ? (new \DateTimeImmutable('@'.$merged['created']))->modify('+'.((int) $merged['expires_in']).' seconds')
                    : new \DateTimeImmutable('+'.((int) ($merged['expires_in'] ?? 3600)).' seconds')
            );
            $this->entityManager->flush();
        }

        return $client;
    }

    public function createSearchConsole(?GscConnection $connection = null): SearchConsole
    {
        return new SearchConsole($this->getAuthenticatedClient($connection));
    }
}
