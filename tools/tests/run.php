<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ktits\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = dirname(__DIR__, 2) . '/api/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

$tests = array_merge(
    require __DIR__ . '/sync-unit-tests.php',
    require __DIR__ . '/sync-store-tests.php',
    require __DIR__ . '/news-images-tests.php'
);
$failed = 0;
$started = microtime(true);

foreach ($tests as $name => $test) {
    try {
        $test();
        echo '[OK] ' . $name . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;
        echo '[FAIL] ' . $name . PHP_EOL;
        echo '       ' . $exception->getMessage() . PHP_EOL;
        echo '       ' . $exception->getFile() . ':' . $exception->getLine() . PHP_EOL;
    }
}

$duration = number_format(microtime(true) - $started, 3, '.', '');
echo PHP_EOL . count($tests) . ' tests, ' . $failed . ' failed, ' . $duration . ' s' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
