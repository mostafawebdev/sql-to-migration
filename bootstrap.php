<?php

declare(strict_types=1);

// Composer's autoloader when it is there (dev and CLI), a plain PSR-4 loader
// otherwise, so the demo can run from a folder with no vendor directory.
$composer = __DIR__ . '/vendor/autoload.php';

if (is_file($composer)) {
    require $composer;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'SqlToMigration\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    });
}
