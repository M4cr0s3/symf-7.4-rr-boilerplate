<?php

declare(strict_types=1);

use App\Infrastructure\Config\StartupConfigurationValidator;
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

$projectDir = dirname(__DIR__);
require_once $projectDir.'/vendor/autoload.php';

$requestedEnv = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');
if ('prod' === $requestedEnv) {
    // Production configuration comes only from the process environment,
    // Docker secrets or an external secret manager. Never load local defaults.
    $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
    $_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
} elseif (is_file($projectDir.'/.env')) {
    new Dotenv()->bootEnv($projectDir.'/.env');
} else {
    // A fresh checkout and CI have no .env (it is created from .env.example
    // for local development). Keep process environment values available to
    // the code below through the same superglobals Dotenv would populate.
    foreach (['APP_ENV', 'APP_DEBUG'] as $name) {
        $value = getenv($name);
        if (false !== $value && !isset($_SERVER[$name]) && !isset($_ENV[$name])) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }
}
$timezone = $_SERVER['APP_TIMEZONE'] ?? $_ENV['APP_TIMEZONE'] ?? (getenv('APP_TIMEZONE') ?: 'UTC');
if (\is_string($timezone) && \in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
    date_default_timezone_set($timezone);
}

/**
 * Boots the shared kernel for one process role and validates its required configuration.
 */
function app_boot_kernel(string $role): Kernel
{
    global $projectDir;

    $_SERVER['APP_ROLE'] = $role;
    $_ENV['APP_ROLE'] = $role;

    $env = (string) ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'dev');
    $debug = filter_var($_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOL);
    $kernel = new Kernel($env, $debug);
    $kernel->boot();

    $validator = $kernel->getContainer()->get(StartupConfigurationValidator::class);
    \assert($validator instanceof StartupConfigurationValidator);
    $validator->validate($role);

    return $kernel;
}
