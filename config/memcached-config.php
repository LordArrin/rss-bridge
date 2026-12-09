<?php

declare(strict_types=1);

$cacheTypeRaw = getenv('CACHE_TYPE');
$cacheType = ($cacheTypeRaw !== false && $cacheTypeRaw !== '') ? $cacheTypeRaw : 'memcached';

$memcachedTypeRaw = getenv('CACHE_MEMCACHED_TYPE');
$memcachedType = ($memcachedTypeRaw !== false && $memcachedTypeRaw !== '') ? $memcachedTypeRaw : 'internal';

if ($cacheType !== 'memcached') {
    return ['MEMCACHED_TYPE' => 'none'];
}

$env = ['MEMCACHED_TYPE' => $memcachedType];

if ($memcachedType === 'internal') {
    $socketPath = '/var/run/memcached/memcached.sock';

    $memoryRaw = getenv('MEMCACHED_MEMORY');
    $memory = ($memoryRaw !== false && $memoryRaw !== '') ? $memoryRaw : '512m';

    $maxConnectionsRaw = getenv('MEMCACHED_CONNECTIONS');
    $maxConnections = ($maxConnectionsRaw !== false && $maxConnectionsRaw !== '') ? (int) $maxConnectionsRaw : 1024;

    $threadsRaw = getenv('MEMCACHED_THREADS');
    $threads = ($threadsRaw !== false && $threadsRaw !== '') ? (int) $threadsRaw : 4;

    $itemSizeLimitBytes = 32 * 1048576;

    if (preg_match('/^(\d+)([mMgG]?)$/', $memory, $memMatch) === 1) {
        $memValue = (int) $memMatch[1];
        $memSuffixRaw = $memMatch[2];
        $memSuffix = strtolower($memSuffixRaw !== '' ? $memSuffixRaw : 'm');

        $memBytes = match ($memSuffix) {
            'm' => $memValue * 1048576,
            'g' => $memValue * 1073741824,
        };

        $safeItemBytes = (int) floor($memBytes * 0.45);
        if ($safeItemBytes > 0 && $safeItemBytes < $itemSizeLimitBytes) {
            $itemSizeLimitBytes = $safeItemBytes;
        }
    }

    $itemSizeLimitMb = max(1, (int) floor($itemSizeLimitBytes / 1048576));
    $itemSizeLimit = $itemSizeLimitMb . 'M';

    $modernRaw = getenv('MEMCACHED_MODERN');
    $modern = ($modernRaw !== false && $modernRaw !== '') ? $modernRaw : 'true';

    $preallocRaw = getenv('MEMCACHED_PREALLOC');
    $prealloc = ($preallocRaw !== false && $preallocRaw !== '') ? $preallocRaw : 'true';

    $lockMemoryRaw = getenv('MEMCACHED_LOCK_MEMORY');
    $lockMemory = ($lockMemoryRaw !== false && $lockMemoryRaw !== '') ? $lockMemoryRaw : 'false';

    $hashPowerRaw = getenv('MEMCACHED_HASH_POWER');
    $hashPower = ($hashPowerRaw !== false && $hashPowerRaw !== '') ? (int) $hashPowerRaw : 16;

    $backlogRaw = getenv('MEMCACHED_BACKLOG');
    $backlog = ($backlogRaw !== false && $backlogRaw !== '') ? (int) $backlogRaw : 1024;

    $idleTimeoutRaw = getenv('MEMCACHED_IDLE_TIMEOUT');
    $idleTimeout = ($idleTimeoutRaw !== false && $idleTimeoutRaw !== '') ? (int) $idleTimeoutRaw : 0;

    $verbosityRaw = getenv('MEMCACHED_VERBOSITY');
    $verbosity = ($verbosityRaw !== false && $verbosityRaw !== '') ? (int) $verbosityRaw : 0;

    $env['MEMCACHED_SOCKET_PATH'] = $socketPath;
    $env['MEMCACHED_MEMORY'] = $memory;
    $env['MEMCACHED_MAX_CONNECTIONS'] = (string) $maxConnections;
    $env['MEMCACHED_THREADS'] = (string) $threads;
    $env['MEMCACHED_ITEM_SIZE_LIMIT'] = $itemSizeLimit;
    $env['MEMCACHED_MODERN'] = $modern;
    $env['MEMCACHED_PREALLOC'] = $prealloc;
    $env['MEMCACHED_LOCK_MEMORY'] = $lockMemory;
    $env['MEMCACHED_HASH_POWER'] = (string) $hashPower;
    $env['MEMCACHED_BACKLOG'] = (string) $backlog;
    $env['MEMCACHED_IDLE_TIMEOUT'] = (string) $idleTimeout;
    $env['MEMCACHED_VERBOSITY'] = (string) $verbosity;

    $args = sprintf(
        '-u memcached -s %s -a 660 -m %s -c %d -t %d -I %s -o hashpower=%d -b %d',
        $socketPath,
        $memory,
        $maxConnections,
        $threads,
        $itemSizeLimit,
        $hashPower,
        $backlog
    );

    if ($idleTimeout > 0) {
        $args .= ' -R ' . $idleTimeout;
    }
    if ($verbosity > 0) {
        $args .= ' -v';
    }
    if ($modern === 'true') {
        $args .= ' -o modern';
    }
    if ($prealloc === 'true') {
        $args .= ' -o slab_reassign -o slab_automove';
    }
    if ($lockMemory === 'true') {
        $args .= ' -k';
    }

    $env['MEMCACHED_ARGS'] = $args;
} else {
    $hostRaw = getenv('CACHE_MEMCACHED_HOST');
    $host = ($hostRaw !== false && $hostRaw !== '') ? $hostRaw : '127.0.0.1';

    $portRaw = getenv('CACHE_MEMCACHED_PORT');
    $port = ($portRaw !== false && $portRaw !== '') ? (int) $portRaw : 11211;

    $env['MEMCACHED_HOST'] = $host;
    $env['MEMCACHED_PORT'] = (string) $port;
}

return $env;
