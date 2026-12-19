<?php
declare(strict_types=1);

namespace Ktits\Core;

final class Environment
{
    public static function load(string $path): void
    {
        if (!\is_file($path) || !\is_readable($path)) {
            return;
        }
        $lines = \file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = \trim($line, " \t\n\r\0\x0B\xEF\xBB\xBF");
            if ($line === '' || \str_starts_with($line, '#') || !\str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = \explode('=', $line, 2);
            $name = \trim($name);
            if (!\preg_match('/^[A-Z_][A-Z0-9_]*$/', $name) || \getenv($name) !== false) {
                continue;
            }
            $value = \trim($value);
            if (\strlen($value) >= 2 && (($value[0] === '"' && \str_ends_with($value, '"')) || ($value[0] === "'" && \str_ends_with($value, "'")))) {
                $value = \substr($value, 1, -1);
            }
            \putenv($name . '=' . $value);
            $_ENV[$name] = $value;
        }
    }
}
