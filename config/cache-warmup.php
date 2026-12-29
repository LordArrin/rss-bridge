#!/usr/bin/php
<?php

declare(strict_types=1);

use RSSBridge\Configuration;
use RSSBridge\Proxies\ProxyFactory;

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

if ($mode === 'proxies') {
    require __DIR__ . '/../vendor/autoload.php';
    require __DIR__ . '/../lib/cli-env.php';
    Configuration::loadConfiguration();
    $container = require __DIR__ . '/../lib/dependencies.php';

    /** @var \RSSBridge\Logger\Logger $logger */
    $logger = $container['logger'];

    $known = ProxyFactory::getKnownProfiles();
    $configured = ProxyFactory::getConfiguredProfiles();
    $configuredMap = array_fill_keys($configured, true);

    $logger->info(sprintf(
        'Proxy warmup: %d known [%s], %d configured [%s]',
        count($known),
        implode(', ', $known),
        count($configured),
        $configured === [] ? 'none' : implode(', ', $configured)
    ));

    foreach ($known as $name) {
        if ($name === 'direct') {
            $state = 'alive (always)';
        } elseif (isset($configuredMap[$name]) === false) {
            $state = 'not configured';
        } else {
            try {
                $proxy = ProxyFactory::fromProfile($name);
                $state = $proxy->isAvailable() === true ? 'alive' : 'DEAD (disabled until container restart)';
            } catch (\Throwable $e) {
                $state = 'error: ' . $e->getMessage();
            }
        }
        $logger->info(sprintf('Proxy warmup:   %-12s => %s', $name, $state));
    }

    exit(0);
}

fwrite(STDERR, "usage: cache-warmup.php wait|chown|proxies\n");
exit(1);
