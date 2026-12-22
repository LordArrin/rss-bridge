<?php

declare(strict_types=1);

/**
 * @var string $page
 */

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="description" content="RSS-Bridge — Generate RSS feeds for websites that don't have one" />
    <meta name="theme-color" content="#E65100" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#120D0B" media="(prefers-color-scheme: dark)">
    <title>RSS-Bridge</title>
    <link href="static/style.css?<?= filemtime(__DIR__ . '/../static/style.css') ?>" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="48x48" href="static/favicon.png?<?= filemtime(__DIR__ . '/../static/favicon.png') ?>">
    <link rel="apple-touch-icon" href="static/apple-touch-icon.png?<?= filemtime(__DIR__ . '/../static/apple-touch-icon.png') ?>">
    <link rel="icon" type="image/svg+xml" sizes="any" href="static/favicon.svg?<?= filemtime(__DIR__ . '/../static/favicon.svg') ?>">
    <link rel="manifest" href="static/site.webmanifest">
    <script src="static/rss-bridge.js?<?= filemtime(__DIR__ . '/../static/rss-bridge.js') ?>" defer></script>
    <script>
        // Check for saved favorites to prevent layout shift during JS initialization
(function() {
    try {
        var favorites = JSON.parse(localStorage.getItem('rssbridge_favorites') || '[]');
        if (favorites.length > 0) {
            document.documentElement.classList.add('has-favorites');
            setTimeout(function() {
                document.documentElement.classList.add('favorites-loaded');
            }, 2500);
        }
    } catch (e) {}
})();
    </script>
    <noscript><style>html.has-favorites .bridge-card{opacity:1;visibility:visible}</style></noscript>
</head>

<body>
    <div class="container">
        <header>
            <a href="./" aria-label="RSS-Bridge homepage">
                <picture>
                    <source srcset="static/logo-header.webp?<?= filemtime(__DIR__ . '/../static/logo-header.webp') ?>" type="image/webp">
                    <img width="400" src="static/logo-header.png?<?= filemtime(__DIR__ . '/../static/logo-header.png') ?>" alt="RSS-Bridge" fetchpriority="high" decoding="async">
                </picture>
            </a>
        </header>

        <!-- Unified notification system (lib/notifications.php) -->
        <?= raw(render_notifications()) ?>

        <!-- Main page content (e.g., frontpage.html.php with bridge cards) -->
        <?= raw($page) ?>
    </div>
</body>
</html>
