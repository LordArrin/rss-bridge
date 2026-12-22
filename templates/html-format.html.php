<?php

declare(strict_types=1);

/**
 * @var string $title
 * @var string $uri
 * @var string $bridge_name
 * @var array<int, array{url: string, name: string, type: string}> $formats
 * @var array<int, array{url: string, title: string, timestamp?: int, datetime?: string, date?: string, author?: string, content: string, enclosures?: array<int, string>, categories?: array<int, string>}> $items
 */

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <meta name="description" content="RSS-Bridge — <?= e($title) ?>" />
    <meta name="theme-color" content="#E65100" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#120D0B" media="(prefers-color-scheme: dark)">
    <title><?= e($title) ?> - RSS-Bridge</title>
    <link href="static/style.css?<?= filemtime(__DIR__ . '/../static/style.css') ?>" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="48x48" href="static/favicon.png">
    <link rel="icon" type="image/svg+xml" sizes="any" href="static/favicon.svg">
    <link rel="apple-touch-icon" href="static/apple-touch-icon.png">
    <link rel="manifest" href="static/site.webmanifest">

    <?php foreach ($formats as $format) : ?>
        <link
            href="<?= e($format['url']) ?>"
            title="<?= e($format['name']) ?>"
            rel="alternate"
            type="<?= e($format['type']) ?>"
        >
    <?php endforeach; ?>

    <meta name="robots" content="noindex, follow">
</head>

<body>
    <div class="container">
        <header>
            <a href="./" aria-label="RSS-Bridge homepage">
                <picture>
                    <source srcset="static/logo-header.webp" type="image/webp">
                    <img width="400" src="static/logo-header.png" alt="RSS-Bridge" fetchpriority="high" decoding="async">
                </picture>
            </a>
        </header>

        <h1 class="pagetitle">
            <a href="<?= e($uri) ?>" target="_blank" rel="noopener noreferrer"><?= e($title) ?></a>
        </h1>

        <div class="buttons">
            <a href="./#bridge-<?= e($bridge_name) ?>" class="button backbutton">
                &larr; back to rss-bridge
            </a>

            <?php foreach ($formats as $format) : ?>
                <a href="<?= e($format['url']) ?>" class="button rss-feed">
                    <?= e($format['name']) ?>
                </a>
            <?php endforeach; ?>

        </div>

        <?php foreach ($items as $item) : ?>
            <section class="feeditem">
                <h2>
                    <a class="itemtitle" href="<?= e($item['url']) ?>" target="_blank" rel="noopener noreferrer">
                        <?= e(strip_tags($item['title'])) ?>
                    </a>
                </h2>

                <div class="item-meta">
                    <?php if (isset($item['timestamp']) === true) : ?>
                        <p>
                            <time datetime="<?= e($item['datetime'] ?? date('c', $item['timestamp'])) ?>">
                                <?= e($item['date'] ?? date('Y-m-d H:i:s P', $item['timestamp'])) ?>
                            </time>
                        </p>
                    <?php endif; ?>

                    <?php if (isset($item['author']) === true && $item['author'] !== '') : ?>
                        <p class="author">by: <?= e($item['author']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="item-content">
                    <!-- Intentionally not escaping for html context -->
                    <?= break_annoying_html_tags($item['content'], true) ?>
                </div>

                <?php if (isset($item['enclosures']) === true && $item['enclosures'] !== []) : ?>
                    <div class="item-attachments">
                        <p>Attachments:</p>
                        <ul>
                            <?php foreach ($item['enclosures'] as $enclosure) : ?>
                                <?php $lastSlash = strrpos($enclosure, '/'); ?>
                                <li class="enclosure">
                                    <a href="<?= e($enclosure) ?>" rel="noopener noreferrer nofollow" target="_blank">
                                        <?= e(substr($enclosure, $lastSlash === false ? 0 : $lastSlash + 1)) ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if (isset($item['categories']) === true && $item['categories'] !== []) : ?>
                    <div class="item-categories">
                        <p>Categories:</p>
                        <ul>
                            <?php foreach ($item['categories'] as $category) : ?>
                                <li class="category"><?= e($category) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
</body>
</html>
