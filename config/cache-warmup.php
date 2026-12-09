#!/usr/bin/php
<?php

declare(strict_types=1);

$mode = $argv[1] ?? '';

if ($mode === 'wait') {
    if (getenv('MEMCACHED_TYPE') === 'internal') {
        $socketRaw = getenv('MEMCACHED_SOCKET_PATH');
        $socket = ($socketRaw !== false && $socketRaw !== '') ? $socketRaw : '/var/run/memcached/memcached.sock';
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            clearstatcache(true, $socket);
            if (file_exists($socket) === true && filetype($socket) === 'socket') {
                $ready = true;
                break;
            }
            sleep(1);
        }
        if ($ready === false) {
            fwrite(STDOUT, "WARNING: memcached socket not ready after 30s\n");
        }
    }
    exit(0);
}

if ($mode === 'chown') {
    @chown('/app/cache', 'nginx');
    @chgrp('/app/cache', 'nginx');
    try {
        if (is_dir('/app/cache') === true) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator('/app/cache', FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                @chown($item->getPathname(), 'nginx');
                @chgrp($item->getPathname(), 'nginx');
            }
        }
    } catch (\Throwable) {
    }
    exit(0);
}

fwrite(STDERR, "usage: cache-warmup.php wait|chown\n");
exit(1);
