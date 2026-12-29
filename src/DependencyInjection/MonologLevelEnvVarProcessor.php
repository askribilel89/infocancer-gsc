<?php

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * Relie le niveau Monolog fichier à APP_DEBUG (1 = debug, 0 = error).
 */
final class MonologLevelEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): mixed
    {
        $debug = filter_var($getEnv($name), FILTER_VALIDATE_BOOLEAN);

        return $debug ? 'debug' : 'error';
    }

    public static function getProvidedTypes(): array
    {
        return ['monologLevel' => 'string'];
    }
}
