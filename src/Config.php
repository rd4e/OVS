<?php
declare(strict_types=1);

namespace Ovs;

final class Config
{
    /**
     * Reads KEY=value lines of a .env file into $_ENV. Lines starting with # are ignored,
     * surrounding quotes are removed.
     */
    public static function readEnv(string $file): void
    {
        if (!is_file($file)) {
            return;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (!preg_match('/^(\w+)\s*=\s*(.*)$/', $line, $m)) {
                continue;
            }

            $value = trim($m[2]);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            $_ENV[$m[1]] = $value;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    public static function require(string $key): string
    {
        $value = self::get($key);
        if ($value === '') {
            throw new \RuntimeException('Missing config value ' . $key . ' in .env');
        }

        return $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);

        return is_numeric($value) ? (int) $value : $default;
    }

    public static function dbDsn(): string
    {
        // Example: mysql:host=127.0.0.1;port=3306;dbname=c1ovs;charset=utf8mb4
        return self::require('DB_OVS_DSN');
    }

    public static function dbUser(): string
    {
        return self::require('DB_OVS_USER');
    }

    public static function dbPassword(): string
    {
        return self::get('DB_OVS_PASSWORD');
    }
}
