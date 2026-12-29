<?php

use App\Kernel;
use App\Service\Ssl\CaBundlePath;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

CaBundlePath::applyToEnvironment();

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
