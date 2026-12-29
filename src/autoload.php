<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 style autoloader for the OpenList\ namespace.
 * No Composer dependency is required.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'OpenList\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
