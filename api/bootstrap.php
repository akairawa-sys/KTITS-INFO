<?php
declare(strict_types=1);

require_once __DIR__ . '/Core/Environment.php';
\Ktits\Core\Environment::load(\dirname(__DIR__) . '/.env');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ktits\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
