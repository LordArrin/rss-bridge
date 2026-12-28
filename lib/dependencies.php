<?php

declare(strict_types=1);

use RSSBridge\BridgeFactory;
use RSSBridge\Caches\CacheFactory;
use RSSBridge\Container;
use RSSBridge\Http\CurlHttpClient;
use RSSBridge\Logger\ErrorLogHandler;
use RSSBridge\Logger\Logger;
use RSSBridge\Logger\SimpleLogger;
use RSSBridge\Logger\StreamHandler;
use RSSBridge\SafeBridgeLoader;
use RSSBridge\BridgeMetadataCache;
use RSSBridge\Actions\ConnectivityAction;
use RSSBridge\Actions\DisplayAction;
use RSSBridge\Actions\FrontpageAction;
use RSSBridge\Actions\HealthAction;
use RSSBridge\Actions\ListAction;
use RSSBridge\Middlewares\BasicAuthMiddleware;
use RSSBridge\Middlewares\CacheMiddleware;
use RSSBridge\Middlewares\ExceptionMiddleware;
use RSSBridge\Middlewares\MaintenanceMiddleware;
use RSSBridge\Middlewares\SecurityMiddleware;
use RSSBridge\Middlewares\TokenAuthenticationMiddleware;

$container = new Container();

// === Actions ===

$container[ConnectivityAction::class] = (fn(Container $c): \RSSBridge\Actions\ConnectivityAction => new ConnectivityAction($c['bridge_factory'], $c['safe_bridge_loader']));

$container[DisplayAction::class] = (fn(Container $c): \RSSBridge\Actions\DisplayAction => new DisplayAction($c['cache'], $c['logger'], $c['bridge_factory'], $c['safe_bridge_loader']));

$container[FrontpageAction::class] = (fn(Container $c): \RSSBridge\Actions\FrontpageAction => new FrontpageAction(
    $c['bridge_factory'],
    $c['safe_bridge_loader'],
    $c['bridge_metadata_cache']
));

$container[HealthAction::class] = (fn(Container $c): \RSSBridge\Actions\HealthAction => new HealthAction($c['safe_bridge_loader'], $c['cache'], $c['bridge_metadata_cache']));

$container[ListAction::class] = (fn(Container $c): \RSSBridge\Actions\ListAction => new ListAction($c['bridge_factory'], $c['safe_bridge_loader']));

// === Core Services ===

$container['bridge_factory'] = (fn(Container $c): \RSSBridge\BridgeFactory => new BridgeFactory($c['cache'], $c['logger']));

$container['safe_bridge_loader'] = (fn(Container $c): \RSSBridge\SafeBridgeLoader => new SafeBridgeLoader($c['bridge_factory'], $c['logger'], $c['cache']));

$container['http_client'] = (fn(): \RSSBridge\Http\CurlHttpClient => new CurlHttpClient());

$container['cache_factory'] = (fn(Container $c): \RSSBridge\Caches\CacheFactory => new CacheFactory($c['logger']));

$container['logger'] = function (): \RSSBridge\Logger\SimpleLogger {
    $logger = new SimpleLogger('rssbridge');

    $appEnv = getenv('APP_ENV');
    if ($appEnv !== false && $appEnv === 'DEV') {
        $logger->addHandler(new ErrorLogHandler(Logger::DEBUG));
    } else {
        $logger->addHandler(new ErrorLogHandler(Logger::INFO));
    }

    // Reading logging config directly from environment with explicit checks
    $filePathRaw = getenv('LOG_FILE_PATH');
    $filePath = ($filePathRaw !== false && $filePathRaw !== '') ? $filePathRaw : '';

    $fileLevelRaw = getenv('LOG_FILE_LEVEL');
    $fileLevel = ($fileLevelRaw !== false && $fileLevelRaw !== '') ? $fileLevelRaw : '';

    if ($filePath !== '' && $fileLevel !== '') {
        $level = array_flip(Logger::LEVEL_NAMES)[strtoupper($fileLevel)] ?? Logger::INFO;
        $logger->addHandler(new StreamHandler($filePath, $level));
    }

    return $logger;
};

$container['cache'] = function (Container $c) {
    $cacheFactory = $c['cache_factory'];
    return $cacheFactory->create(null);
};

$container['bridge_metadata_cache'] = (fn(Container $c): \RSSBridge\BridgeMetadataCache => new BridgeMetadataCache(
    $c['cache'],
    [
        __DIR__ . '/../bridges-v2',
    ]
));

// === Middlewares ===

$container[BasicAuthMiddleware::class] = (fn(): \RSSBridge\Middlewares\BasicAuthMiddleware => new BasicAuthMiddleware());

$container[CacheMiddleware::class] = (fn(Container $c): \RSSBridge\Middlewares\CacheMiddleware => new CacheMiddleware($c['cache']));

$container[ExceptionMiddleware::class] = (fn(Container $c): \RSSBridge\Middlewares\ExceptionMiddleware => new ExceptionMiddleware($c['logger']));

$container[MaintenanceMiddleware::class] = (fn(): \RSSBridge\Middlewares\MaintenanceMiddleware => new MaintenanceMiddleware());

$container[SecurityMiddleware::class] = (fn(): \RSSBridge\Middlewares\SecurityMiddleware => new SecurityMiddleware());

$container[TokenAuthenticationMiddleware::class] = (fn(): \RSSBridge\Middlewares\TokenAuthenticationMiddleware => new TokenAuthenticationMiddleware());

return $container;
