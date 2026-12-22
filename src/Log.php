<?php
declare(strict_types=1);

namespace Ovs;

/**
 * Minimal file logger: var/log/ovs-YYYY-MM-DD.log, also echoed to STDERR on the command line.
 */
final class Log
{
    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $line = sprintf(
            "[%s] %s: %s%s\n",
            date('c'),
            $level,
            $message,
            $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        $dir = OVS_ROOT . '/var/log';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/ovs-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $line);
        }
    }
}
