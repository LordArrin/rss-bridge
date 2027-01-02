#!/usr/bin/php
<?php

declare(strict_types=1);

const S6_ENV_DIR = '/run/s6/container_environment';

// load-env already applied TZ system-wide; make sure this process uses it too.
$tzRaw = getenv('TZ');
if ($tzRaw === false || $tzRaw === '') {
    $tzRaw = is_readable('/etc/TZ') === true ? trim((string) file_get_contents('/etc/TZ')) : '';
}
if ($tzRaw !== '') {
    @date_default_timezone_set($tzRaw);
}

function note(string $message): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ' . rtrim($message, "\n") . "\n");
}

function fail(string $message): void
{
    note('ERROR: ' . $message);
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
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') === true) {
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

/**
 * Compile-checks every bridge once at startup (root, CLI) and writes a verdict
 * map that the FPM workers consume read-only. This moves the isolated sandbox
 * out of the per-request path so exec() can stay disabled in the FPM pool.
 *
 * Each bridge is required in its own short-lived PHP subprocess (same sandbox
 * as BridgeFactory): a fatal compile error or signature mismatch in one bridge
 * cannot take down the others or this process. A bridge loads at runtime only
 * if its verdict is positive and its file is byte-identical to the checked one.
 */
function compileBridgeVerdicts(): void
{
    $dir = '/app/bridges-v2';
    if (is_dir($dir) === false) {
        return;
    }
    $files = glob($dir . '/*Bridge.php');
    if ($files === false) {
        $files = [];
    }

    $vendor = '/app/vendor/autoload.php';
    $php = '/usr/bin/php';
    $timeout = is_executable('/usr/bin/timeout') === true ? '/usr/bin/timeout 30 ' : '';
    $verdicts = [];
    $failed = 0;

    foreach ($files as $file) {
        $real = realpath($file);
        if ($real === false) {
            continue;
        }
        $sha = hash_file('sha256', $real);
        if ($sha === false) {
            continue;
        }

        $tmpBase = tempnam(sys_get_temp_dir(), 'rssbridge_compile_');
        if ($tmpBase === false) {
            continue;
        }
        $script = $tmpBase . '.php';
        $resultFile = $tmpBase . '.result';
        if (@rename($tmpBase, $script) === false) {
            @unlink($tmpBase);
            continue;
        }

        $code = "<?php\nset_time_limit(30);\nrequire '" . addslashes($vendor) . "';\ntry {\n    require '" . addslashes($real) . "';\n    \$w = file_put_contents('" . addslashes($resultFile) . "', 'SANDBOX_SUCCESS');\n    exit(\$w === false ? 3 : 0);\n} catch (\\Throwable \$e) {\n    \$w = file_put_contents('" . addslashes($resultFile) . "', 'SANDBOX_EXCEPTION: ' . \$e->getMessage());\n    exit(\$w === false ? 3 : 0);\n}\n";
        file_put_contents($script, $code);

        $cmd = $timeout . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' 2>&1';
        $output = [];
        $rc = 0;
        exec($cmd, $output, $rc);

        $result = is_file($resultFile) === true ? (string) file_get_contents($resultFile) : '';
        $ok = ($result === 'SANDBOX_SUCCESS' && $rc === 0);
        $verdicts[$real] = ['ok' => $ok, 'php' => PHP_VERSION_ID, 'sha256' => $sha];
        @unlink($script);
        @unlink($resultFile);

        if ($ok === false) {
            $failed++;
            $detail = $result !== '' ? $result : trim(implode("\n", $output));
            note('Compile check FAILED: ' . basename($file) . ' (' . $detail . ')');
        }
    }

    $json = json_encode($verdicts, JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents('/app/bridge-verdicts.json', $json) === false) {
        fail('cannot write /app/bridge-verdicts.json');
    }
    @chmod('/app/bridge-verdicts.json', 0644);
    note('Bridge compile verdicts: ' . count($verdicts) . ' checked, ' . $failed . ' failed');
}

if (is_file('/config/.bridges') === true) {
    if (copy('/config/.bridges', '/app/.bridges') === false) {
        fail('cannot import /config/.bridges');
    }
    @chgrp('/app/.bridges', 'nginx');
    @chmod('/app/.bridges', 0640);
    note('Bridges config: imported from /config/.bridges');
} else {
    note('Bridges config: using default (.bridges.default)');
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
        @chmod($target, 0644);
        $bridgeCount++;
    }
}
note($bridgeCount === 0 ? 'Bridges code: no custom bridges' : 'Bridges code: imported ' . $bridgeCount . ' custom bridges');

// Compile-check all bridges once (root) so FPM never needs exec().
compileBridgeVerdicts();

// /app/cache may be a fresh tmpfs mount: ensure the opcache subdir exists.
if (is_dir('/app/cache/opcache') === false) {
    mkdir('/app/cache/opcache', 0750, true);
}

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
    fail('/app/vendor/autoload.php is missing; rebuild the image instead of mounting over /app without vendor');
}

$memcachedEnv = (static function (): array {
    return require '/app/config/memcached-config.php';
})();
writeEnvDir($memcachedEnv);
applyEnv($memcachedEnv);

$memcachedType = getenv('MEMCACHED_TYPE');

if ($memcachedType === 'none') {
    note('Cache: backend ' . $cacheType . ' (memcached skipped)');
} elseif ($memcachedType === 'external') {
    $host = (string) getenv('MEMCACHED_HOST');
    $port = (int) getenv('MEMCACHED_PORT');
    note('Cache: external (' . $host . ':' . $port . ')');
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
    note('Cache: internal (' . $socket . ')');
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
