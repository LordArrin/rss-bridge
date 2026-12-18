<?php

declare(strict_types=1);

(static function (): void {
    $s6EnvDir = '/run/s6/container_environment';
    if (is_dir($s6EnvDir) === false) {
        return;
    }
    $entries = scandir($s6EnvDir);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if (preg_match('/^[A-Za-z0-9_]+$/', $entry) !== 1) {
            continue;
        }
        if (getenv($entry) !== false) {
            continue;
        }
        $path = $s6EnvDir . '/' . $entry;
        if (is_file($path) === false || is_readable($path) === false) {
            continue;
        }
        $value = file_get_contents($path);
        if ($value === false) {
            continue;
        }
        $value = rtrim($value, "\r\n");
        putenv($entry . '=' . $value);
        $_ENV[$entry] = $value;
    }
})();
