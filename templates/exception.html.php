<?php

declare(strict_types=1);

use RSSBridge\Utils\Url;

/**
 * This template is used for rendering exceptions
 *
 * @var \Throwable $e
 */

// Read environment mode directly from env var (set by /bin/load-env)
// Default to PROD for security if not set.
$isDev = (getenv('APP_ENV') === 'DEV');
?>
<div class="error">

    <?php if ($e instanceof \HttpException) : ?>
        <?php if ($e instanceof \CloudFlareException) : ?>
            <h2>The website is protected by an anti-bot system</h2>
            <p>
                RSS-Bridge tried to fetch a website, but the request was blocked
                by an anti-bot protection (such as Cloudflare, DataDome or similar).
            </p>
            <p>
                These systems are designed to block non-human traffic.
                If this site is frequently blocked, contact bridge maintainer ASAP.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 400) : ?>
            <h2>400 Bad Request</h2>
            <p>
                This is usually caused by an incorrectly constructed http request.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 403) : ?>
            <h2>403 Forbidden</h2>
            <p>
                The HTTP 403 Forbidden response status code indicates that the
                server understands the request but refuses to authorize it.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 404) : ?>
            <h2>404 Page Not Found</h2>
            <p>
                RSS-Bridge tried to fetch a page on a website.
                But it doesn't exist.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 429) : ?>
            <h2>429 Too Many Requests</h2>
            <p>
                RSS-Bridge tried to fetch a website.
                They told us to try again later.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 503) : ?>
            <h2>503 Service Unavailable</h2>
            <p>
                Common causes are a server that is down for maintenance
                or that is overloaded.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 0) : ?>
            <p>
                See
                <a href="https://curl.haxx.se/libcurl/c/libcurl-errors.html">
                    https://curl.haxx.se/libcurl/c/libcurl-errors.html
                </a>
                for description of the curl error code.
            </p>
        <?php else : ?>
            <p>
                <a href="https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/<?= e((string) $e->getCode()) ?>">
                    https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/<?= e((string) $e->getCode()) ?>
                </a>
            </p>
        <?php endif; ?>

    <?php else : ?>
        <?php if ($e->getCode() === 10) : ?>
            <h2>The rss feed is fully empty</h2>
            <p>
                RSS-Bridge tried parse the empty string as xml.
                The fetched url is not pointing to real xml.
            </p>
        <?php endif; ?>

        <?php if ($e->getCode() === 11) : ?>
            <h2>There is something wrong with the rss feed</h2>
            <p>
                RSS-Bridge tried parse xml. It failed. The xml is probably broken.
            </p>
        <?php endif; ?>
    <?php endif; ?>

    <h2>Details</h2>

    <div class="error-details">
        <div class="error-type">
            <strong>Type:</strong> <?= e($e::class) ?>
        </div>

        <div>
            <strong>Code:</strong> <?= e((string) $e->getCode()) ?>
        </div>

        <div class="error-message">
            <strong>Message:</strong> <?= e(Url::sanitizeRoot($e->getMessage())) ?>
        </div>

        <?php if ($isDev === true) : ?>
            <div>
                <strong>File:</strong> <?= e(Url::sanitizeRoot($e->getFile())) ?>
            </div>

            <div>
                <strong>Line:</strong> <?= e((string) $e->getLine()) ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($isDev === true) : ?>
        <h2>Trace</h2>

        <?php foreach (Url::traceFromException($e) as $i => $frame) : ?>
            <code>
                #<?= $i ?> <?= e(Url::frameToCallPoint($frame)) ?>
            </code>
            <br>
        <?php endforeach; ?>

        <br>
    <?php endif; ?>

    <h2>Context</h2>

    <div>
        <strong>Query:</strong> <?= e(Url::sanitizeQueryString($_SERVER['QUERY_STRING'] ?? '')) ?>
    </div>

    <div>
        <strong>Version:</strong> <?= e(get_rssbridge_version()) ?>
    </div>

    <?php if ($isDev === true) : ?>
        <div>
            <strong>OS:</strong> <?= e(PHP_OS_FAMILY) ?>
        </div>

        <div>
            <strong>PHP:</strong> <?= e(PHP_VERSION) ?>
        </div>
    <?php endif; ?>

    <br>

    <a href="/">Go back</a>
</div>
