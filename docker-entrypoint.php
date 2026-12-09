#!/usr/bin/php
<?php

declare(strict_types=1);

const S6_ENV_DIR = '/run/s6/container_environment';

function out(string $message): void
{
    fwrite(STDOUT, $message . "\n");
}

function fail(string $message): void
{
    fwrite(STDERR, 'ERROR: ' . $message . "\n");
    exit(1);
}

function applyEnv(array $env): void
{
    foreach ($env as $key => $value) {
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }
}

function writeEnvDir(array $env): void
{
    foreach ($env as $key => $value) {
        if (file_put_contents(S6_ENV_DIR . '/' . $key, $value . "\n") === false) {
            fail('cannot write env ' . $key);
        }
    }
}

function chownRecursive(string $path, string $user, string $group): void
{
    @chown($path, $user);
    @chgrp($path, $group);
    if (is_dir($path) === false) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        @chown($item->getPathname(), $user);
        @chgrp($item->getPathname(), $group);
    }
}

function clearDir(string $dir): void
{
    if (is_dir($dir) === false) {
        return;
    }
    $entries = scandir($dir);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) === true && is_link($path) === false) {
            clearDir($path);
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}

if (is_file('/config/.bridges') === true) {
    if (copy('/config/.bridges', '/app/.bridges') === false) {
        fail('cannot import /config/.bridges');
    }
    @chown('/app/.bridges', 'nginx');
    @chgrp('/app/.bridges', 'nginx');
    @chmod('/app/.bridges', 0644);
    out('Bridges config: imported from /config/.bridges');
} else {
    out('Bridges config: using default (.bridges.default)');
}

$bridgeCount = 0;
if (is_dir('/config/bridges-v2') === true) {
    $files = glob('/config/bridges-v2/*.php');
    if ($files === false) {
        $files = [];
    }
    foreach ($files as $file) {
        if (is_file($file) === false) {
            continue;
        }
        $name = basename($file);
        if (str_contains($name, ' ') === true) {
            continue;
        }
        if (is_dir('/app/bridges-v2') === false) {
            mkdir('/app/bridges-v2', 0755, true);
        }
        $target = '/app/bridges-v2/' . $name;
        if (copy($file, $target) === false) {
            fail('cannot import bridge ' . $name);
        }
        @chown($target, 'nginx');
        @chgrp($target, 'nginx');
        @chmod($target, 0644);
        $bridgeCount++;
    }
}
out($bridgeCount === 0 ? 'Bridges code: no custom bridges' : 'Bridges code: imported ' . $bridgeCount . ' custom bridges');

chownRecursive('/app/cache', 'nginx', 'nginx');
@chmod('/app/cache/opcache', 0750);
clearDir('/app/cache/opcache');

$cacheTypeRaw = getenv('CACHE_TYPE');
$cacheType = ($cacheTypeRaw !== false && $cacheTypeRaw !== '') ? $cacheTypeRaw : 'memcached';

if ($cacheType === 'file') {
    $cachePathRaw = getenv('CACHE_FILE_PATH');
    $cachePath = ($cachePathRaw !== false && $cachePathRaw !== '') ? $cachePathRaw : '/app/cache';
    $entries = scandir($cachePath);
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $cachePath . '/' . $entry;
            if (is_file($path) === true && str_ends_with($entry, '.lock') === true) {
                @unlink($path);
            }
        }
    }
}

if (is_file('/app/vendor/autoload.php') === false) {
    fwrite(STDERR, "ERROR: /app/vendor/autoload.php is missing; the image ships a baked vendor directory.\n");
    fwrite(STDERR, "Rebuild the image instead of mounting over /app without vendor.\n");
    exit(1);
}

$memcachedEnv = (static function (): array {
    return require '/app/config/memcached-config.php';
})();
writeEnvDir($memcachedEnv);
applyEnv($memcachedEnv);

$memcachedType = getenv('MEMCACHED_TYPE');

if ($memcachedType === 'none') {
    out('Cache: backend ' . $cacheType . ' (memcached skipped)');
} elseif ($memcachedType === 'external') {
    $host = (string) getenv('MEMCACHED_HOST');
    $port = (int) getenv('MEMCACHED_PORT');
    out('Cache: external (' . $host . ':' . $port . ')');
    for ($i = 1; $i <= 10; $i++) {
        $connection = @fsockopen($host, $port, $errno, $errstr, 1.0);
        if (is_resource($connection) === true) {
            fclose($connection);
            break;
        }
        if ($i === 10) {
            fail('External memcached unavailable');
        }
        sleep(1);
    }
} else {
    $socket = (string) getenv('MEMCACHED_SOCKET_PATH');
    out('Cache: internal (' . $socket . ')');
    $dir = dirname($socket);
    if (is_dir($dir) === false) {
        mkdir($dir, 0770, true);
    }
    @chown($dir, 'memcached');
    @chgrp($dir, 'nginx');
    @chmod($dir, 0770);
    if (file_exists($socket) === true) {
        @unlink($socket);
    }
}

exit(0);
