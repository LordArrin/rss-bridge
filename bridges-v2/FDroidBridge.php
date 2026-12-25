<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function strip_invisible_unicode;
use function urljoin;

final class FDroidBridge extends BridgeAbstract
{
    public const NAME = 'F-Droid';
    public const URI = 'https://f-droid.org/';
    public const DESCRIPTION = 'Returns application version updates from F-Droid';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        '' => [
            'package' => [
                'name' => 'Package name',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'com.aurora.store',
                'pattern' => '^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => 20,
                'title' => 'Maximum number of versions to return',
            ],
        ],
    ];

    private const string BASE_URL = 'https://f-droid.org/en/packages/';
    private const string PACKAGE_PATTERN = '/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$/';
    private const array CONTENT_SELECTORS = [
        '.package-version-download',
        '.package-version-requirement',
        '.package-version-source',
    ];

    private string $package = '';
    private string $appName = '';
    private ?string $appIcon = null;

    public function collectData(): void
    {
        $package = (string) $this->getInput('package');
        if (preg_match(self::PACKAGE_PATTERN, $package) === 0) {
            throwClientException('Invalid package name format.');
        }
        $this->package = $package;

        $limit = (int) ($this->getInput('limit') ?? 20);
        if ($limit < 1) {
            $limit = 20;
        }

        $pageUrl = self::BASE_URL . rawurlencode($package) . '/';
        $dom = getSimpleHTMLDOM($pageUrl);

        // Absolutize every link once so extracted fragments carry usable URLs.
        foreach ($dom->querySelectorAll('a[href]') as $a) {
            $href = $a->getAttribute('href') ?? '';
            if ($href !== '') {
                $a->setAttribute('href', urljoin($pageUrl, $href));
            }
        }

        $titleNode = $dom->querySelector('.package-title h3');
        $this->appName = strip_invisible_unicode(trim($titleNode->textContent ?? ''));

        $iconNode = $dom->querySelector('img.package-icon');
        $iconSrc = $iconNode?->getAttribute('src') ?? '';
        $this->appIcon = $iconSrc !== '' ? urljoin($pageUrl, $iconSrc) : null;

        // The suggested version's changelog lives in a top-level block, not inside its <li>.
        $topNode = $dom->querySelector('#whats_new div[dir="auto"]');
        $topWhatsNew = $topNode->innerHTML ?? '';

        $count = 0;
        foreach ($dom->querySelectorAll('.package-versions-list .package-version') as $li) {
            if ($count >= $limit) {
                break;
            }

            $header = $li->querySelector('.package-version-header');
            if ($header === null) {
                continue;
            }

            $anchorNames = [];
            foreach ($header->querySelectorAll('a[name]') as $a) {
                $anchorNames[] = $a->getAttribute('name') ?? '';
            }
            $versionName = $anchorNames[0] ?? '';
            $versionCode = $anchorNames[1] ?? '';
            if ($versionName === '') {
                continue;
            }

            $timestamp = null;
            // Explicit cast satisfies PHPStan level 8 if it infers ?string for textContent
            $text = (string) $header->textContent;
            $pieces = explode('Added on ', $text, 2);
            $dateStr = trim($pieces[1] ?? '');
            if ($dateStr !== '') {
                $dt = \DateTimeImmutable::createFromFormat('!M j, Y', $dateStr);
                if ($dt !== false) {
                    $timestamp = $dt->getTimestamp();
                } else {
                    $ts = strtotime($dateStr);
                    if ($ts !== false) {
                        $timestamp = $ts;
                    }
                }
            }

            $parts = [];
            $changelogHtml = $this->extractChangelog($li, $topWhatsNew);
            if ($changelogHtml !== '') {
                $parts[] = $changelogHtml;
            }
            foreach (self::CONTENT_SELECTORS as $selector) {
                $node = $li->querySelector($selector);
                if ($node !== null) {
                    $parts[] = $node->innerHTML;
                }
            }
            $content = break_annoying_html_tags(implode('<br>', $parts));

            $item = [
                'title' => strip_invisible_unicode(trim($versionName)),
                'uri' => $pageUrl . '#' . rawurlencode($versionName),
                'content' => $content,
                'uid' => sprintf('fdroid-%s-%s', $package, $versionCode !== '' ? $versionCode : $versionName),
            ];
            if ($timestamp !== null) {
                $item['timestamp'] = $timestamp;
            }
            $this->items[] = $item;
            $count++;
        }

        if ($this->items === []) {
            throwServerException('No versions found. The package may not exist or the page layout changed.');
        }
    }

    public function getName(): string
    {
        return $this->appName !== '' ? $this->appName : parent::getName();
    }

    public function getURI(): string
    {
        return $this->package !== '' ? self::BASE_URL . rawurlencode($this->package) . '/' : parent::getURI();
    }

    public function getIcon(): string
    {
        return $this->appIcon ?? parent::getIcon();
    }

    private function extractChangelog(\Dom\Element $li, string $topWhatsNew): string
    {
        $whatsNew = $li->querySelector('.package-whats-new');
        if ($whatsNew === null) {
            $prev = $li->previousElementSibling;
            if ($prev !== null && $prev->classList->contains('package-whats-new') === true) {
                $whatsNew = $prev;
            }
        }

        if ($whatsNew !== null) {
            $body = $whatsNew->querySelector('div[dir="auto"]');
            return $body->innerHTML ?? $whatsNew->innerHTML;
        }

        if ($topWhatsNew !== '' && $li->querySelector('a[name="suggested"]') !== null) {
            return $topWhatsNew;
        }

        return '';
    }
}
