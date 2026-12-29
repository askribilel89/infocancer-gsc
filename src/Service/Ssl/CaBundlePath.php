<?php

namespace App\Service\Ssl;

/**
 * Résout le bundle CA Mozilla (nécessaire sous WAMP/Windows pour cURL/Guzzle).
 */
final class CaBundlePath
{
    public static function resolve(): ?string
    {
        $candidates = [
            \dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'certs'.DIRECTORY_SEPARATOR.'cacert.pem',
            ini_get('curl.cainfo') ?: null,
            ini_get('openssl.cafile') ?: null,
            getenv('SSL_CERT_FILE') ?: null,
            getenv('CURL_CA_BUNDLE') ?: null,
        ];

        foreach ($candidates as $path) {
            if (!\is_string($path) || '' === trim($path)) {
                continue;
            }
            $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($path, " \t\"'"));
            if (is_file($normalized)) {
                return $normalized;
            }
        }

        return null;
    }

    /**
     * Applique le bundle CA aux variables d’environnement utilisées par cURL/OpenSSL/Guzzle.
     */
    public static function applyToEnvironment(): void
    {
        $ca = self::resolve();
        if (null === $ca) {
            return;
        }

        putenv('SSL_CERT_FILE='.$ca);
        putenv('CURL_CA_BUNDLE='.$ca);
        $_ENV['SSL_CERT_FILE'] = $ca;
        $_ENV['CURL_CA_BUNDLE'] = $ca;
        $_SERVER['SSL_CERT_FILE'] = $ca;
        $_SERVER['CURL_CA_BUNDLE'] = $ca;

        if ('' === (string) ini_get('curl.cainfo')) {
            @ini_set('curl.cainfo', $ca);
        }
        if ('' === (string) ini_get('openssl.cafile')) {
            @ini_set('openssl.cafile', $ca);
        }
    }
}
