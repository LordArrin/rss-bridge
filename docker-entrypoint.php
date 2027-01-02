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
 * Compile-checks every bridge once at startup and writes a verdict map that
 * the FPM workers consume read-only. The check runs as the unprivileged nginx
 * user via s6-setuidgid: bridge code never executes as root.
 *
 * One PHP subprocess requires all bridges sequentially, writing a progress
 * marker after each one (same layout as FPM: all bridges share one process).
 * A fatal error kills the runner; the marker identifies the culprit, which is
 * marked failed and excluded, and the pass restarts without it. Catchable
 * exceptions are recorded per bridge and do not stop the pass. Healthy case:
 * a single PHP boot instead of one boot per bridge.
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

    $setuidgid = '/command/s6-setuidgid';
    if (is_executable($setuidgid) === false) {
        fail('s6-setuidgid not found; refusing to compile bridges as root');
    }
    $vendor = '/app/vendor/autoload.php';
    $php = '/usr/bin/php';
    $timeout = is_executable('/usr/bin/timeout') === true ? '/usr/bin/timeout 30 ' : '';

    $pending = [];
    foreach ($files as $file) {
        $real = realpath($file);
        if ($real === false) {
            continue;
        }
        $sha = hash_file('sha256', $real);
        if ($sha === false) {
            continue;
        }
        $pending[$real] = $sha;
    }

    $tmpBase = tempnam(sys_get_temp_dir(), 'rssbridge_compile_');
    if ($tmpBase === false) {
        fail('cannot create compile sandbox files');
    }
    $runner = $tmpBase . '.php';
    $listFile = $tmpBase . '.list.json';
    $progressFile = $tmpBase . '.progress';
    $errFile = $tmpBase . '.errors.json';
    if (@rename($tmpBase, $runner) === false) {
        @unlink($tmpBase);
        fail('cannot prepare compile runner');
    }

    $code = "<?php\nset_time_limit(0);\nrequire '" . addslashes($vendor) . "';\n"
        . "\$list = json_decode((string) file_get_contents('" . addslashes($listFile) . "'), true);\n"
        . "if (is_array(\$list) === false) { exit(3); }\n"
        . "\$errors = [];\n"
        . "foreach (\$list as \$i => \$path) {\n"
        . "    try { require \$path; } catch (Throwable \$e) { \$errors[(string) \$i] = \$e->getMessage(); }\n"
        . "    file_put_contents('" . addslashes($progressFile) . "', (string) \$i);\n"
        . "}\n"
        . "file_put_contents('" . addslashes($errFile) . "', (string) json_encode(\$errors));\n"
        . "file_put_contents('" . addslashes($progressFile) . "', 'DONE');\n";
    file_put_contents($runner, $code);
    // tempnam() creates files 0600 root-owned; the nginx subprocess reads them.
    @chown($runner, 'nginx');
    @chgrp($runner, 'nginx');

    $verdicts = [];
    $failed = 0;

    while ($pending !== []) {
        $paths = array_keys($pending);
        $listJson = json_encode($paths);
        if ($listJson === false || file_put_contents($listFile, $listJson) === false) {
            fail('cannot write compile list');
        }
        @chown($listFile, 'nginx');
        @chgrp($listFile, 'nginx');
        @unlink($progressFile);
        @unlink($errFile);

        $cmd = $setuidgid . ' nginx ' . $timeout . escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' 2>&1';
        $output = [];
        $rc = 0;
        exec($cmd, $output, $rc);

        $progress = is_file($progressFile) === true ? (string) file_get_contents($progressFile) : '';
        $errors = [];
        if (is_file($errFile) === true) {
            $decoded = json_decode((string) file_get_contents($errFile), true);
            if (is_array($decoded) === true) {
                $errors = $decoded;
            }
        }

        $done = $progress === 'DONE';
        $last = ctype_digit($progress) === true ? (int) $progress : -1;
        if ($last >= count($paths)) {
            $last = count($paths) - 1;
        }
        $stop = $done === true ? count($paths) : $last + 1;

        for ($i = 0; $i < $stop; $i++) {
            $path = $paths[$i];
            $msg = $errors[(string) $i] ?? null;
            $ok = $msg === null;
            $verdicts[$path] = ['ok' => $ok, 'php' => PHP_VERSION_ID, 'sha256' => $pending[$path]];
            unset($pending[$path]);
            if ($ok === false) {
                $failed++;
                note('Compile check FAILED: ' . basename($path) . ' (' . (is_string($msg) === true ? $msg : 'unknown error') . ')');
            }
        }

        if ($done === false) {
            if ($stop >= count($paths)) {
                // All requires succeeded but the runner died before DONE:
                // conservatively fail the last bridge of this pass.
                $lastPath = $paths[count($paths) - 1];
                $verdicts[$lastPath]['ok'] = false;
                $failed++;
                note('Compile check FAILED: ' . basename($lastPath) . ' (runner died after last require)');
            } else {
                $culprit = $paths[$stop];
                $detail = trim(implode("\n", $output));
                $verdicts[$culprit] = ['ok' => false, 'php' => PHP_VERSION_ID, 'sha256' => $pending[$culprit]];
                unset($pending[$culprit]);
                $failed++;
                note('Compile check FAILED: ' . basename($culprit) . ' (fatal: ' . ($detail !== '' ? $detail : 'no output, rc=' . $rc) . ')');
            }
        }
    }

    @unlink($runner);
    @unlink($listFile);
    @unlink($progressFile);
    @unlink($errFile);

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

// Compile-check all bridges once (as nginx) so FPM never needs exec().
compileBridgeVerdicts();

// /app/cache may be a fresh tmpfs mount: ensure the opcache subdir exists.
if (is_dir('/app/cache/opcache') === false) {
    mkdir('/app/cache/opcache', 0750, true);
}

chownRecursive('/app/cache', 'nginx', 'nginx');
@chmod('/app/cache/opcache', 0750);
clearDir('/app/cache/opcache');

// nginx scratch lives under /tmp (noexec tmpfs). nginx creates only the leaf
// temp dirs (single-level mkdir); the root-owned parent must exist first.
// Workers write inside the leaves, never into the parent.
if (is_dir('/tmp/nginx') === false) {
    mkdir('/tmp/nginx', 0755, true);
}
@chown('/tmp/nginx', 'root');
@chgrp('/tmp/nginx', 'root');
@chmod('/tmp/nginx', 0755);

// FPM socket dir: root-owned. The root master creates the socket; workers
// only connect (x on dir, w on the 0660 socket) — no write access to the dir.
if (is_dir('/run/php') === false) {
    mkdir('/run/php', 0755, true);
}
@chown('/run/php', 'root');
@chgrp('/run/php', 'root');
@chmod('/run/php', 0755);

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
    // 0750: the memcached uid owns the dir and creates the socket; group
    // nginx only needs x to reach it — no file planting by PHP workers.
    $dir = dirname($socket);
    if (is_dir($dir) === false) {
        mkdir($dir, 0750, true);
    }
    @chown($dir, 'memcached');
    @chgrp($dir, 'nginx');
    @chmod($dir, 0750);
    if (file_exists($socket) === true) {
        @unlink($socket);
    }
}

exit(0);
