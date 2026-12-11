<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// Isolation des caches de test par processus (voir config/packages/cache.yaml, when@test).
$_SERVER['TEST_POOL_ID'] = $_ENV['TEST_POOL_ID'] = (string) getmypid();
putenv('TEST_POOL_ID='.getmypid());
