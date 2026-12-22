<?php
declare(strict_types=1);

/**
 * Shared bootstrap for the hook and the worker: autoloader, .env, error handling.
 */

const OVS_ROOT = __DIR__;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ovs\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = OVS_ROOT . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Ovs\Config::readEnv(OVS_ROOT . '/.env');

date_default_timezone_set('Europe/Berlin');
ini_set('display_errors', '0');
error_reporting(E_ALL);
