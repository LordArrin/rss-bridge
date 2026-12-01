<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;

final class FirefoxAddonsBridge extends BridgeAbstract
{
    public const NAME = 'Firefox Add-ons';
    public const URI = 'https://addons.mozilla.org/';
    public const DESCRIPTION = 'Returns version history for a Firefox Add-on';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        0 => [
            'id' => [
                'name' => 'Add-on ID',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'ublock-origin',
            ],
        ],
    ];

    private const int VERSIONS_LIMIT = 20;

    private const string OUTGOING_REGEX = '/https:\/\/prod\.outgoing\.prod\.webservices\.mozgcp\.net\/v1\/[A-Za-z0-9]+\//';

    private const string LINK_REGEX = '$(https?://[a-z0-9_./?=&#%+-]+)(?![^<>]*>)$i';

    private const array APP_NAMES = [
        'firefox' => 'Firefox',
        'android' => 'Firefox for Android',
    ];

    private const array CSS = [
        'p' => 'margin:8px 0; text-align:left;',
        'ul' => 'display:block; float:none; clear:both; list-style-type:disc; margin:8px 0; padding-left:24px;',
        'ol' => 'display:block; float:none; clear:both; list-style-type:decimal; margin:8px 0; padding-left:24px;',
        'li' => 'display:list-item; margin:6px 0; text-align:left;',
        'code' => 'font-family:monospace; font-size:13px;',
    ];

    private string $feedName = '';
    private string $feedIcon = '';

    public function collectData(): void
    {
        $id = trim((string) $this->getInput('id'));
        if ($id === '') {
            throwClientException('Add-on ID is required');
        }

        $detail = $this->fetchJson(self::URI . 'api/v5/addons/addon/' . rawurlencode($id) . '/?lang=en-US');

        $slug = self::str($detail['slug'] ?? null);
        if ($slug === '') {
            $slug = $id;
        }

        $this->feedName = self::translated($detail['name'] ?? null);
        $this->feedIcon = self::str($detail['icon_url'] ?? null);

        $authorNames = [];
        foreach (self::arr($detail['authors'] ?? null) as $author) {
            $name = self::str(self::arr($author)['name'] ?? null);
            if ($name !== '') {
                $authorNames[] = $name;
            }
        }
        $author = implode(', ', $authorNames);

        $versions = $this->fetchJson(self::URI . 'api/v5/addons/addon/' . rawurlencode($id) . '/versions/?lang=en-US&page_size=' . self::VERSIONS_LIMIT);
        $results = self::arr($versions['results'] ?? null);
        if ($results === []) {
            throwServerException('No versions found for this add-on');
        }

        foreach ($results as $version) {
            $version = self::arr($version);
            $number = self::str($version['version'] ?? null);
            if ($number === '') {
                continue;
            }

            $versionId = self::int($version['id'] ?? null, 0);
            $uri = $versionId > 0 ? self::URI . 'en-US/firefox/addon/' . rawurlencode($slug) . '/versions/' . $versionId . '/' : $this->versionsUrl($slug);

            $item = [
                'title' => 'Version ' . $number,
                'uri' => $uri,
                'uid' => $slug . '-' . $number,
                'content' => $this->buildContent($version),
            ];

            if ($author !== '') {
                $item['author'] = $author;
            }

            $file = self::arr($version['file'] ?? null);
            $date = self::str($file['created'] ?? null);
            if ($date === '') {
                $date = self::str($version['reviewed'] ?? null);
            }
            $timestamp = $date !== '' ? strtotime($date) : false;
            if ($timestamp !== false && $timestamp > 0) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No versions could be extracted. The API response may have changed.');
        }
    }

    /**
     * @param array<array-key, mixed> $version
     */
    private function buildContent(array $version): string
    {
        $parts = [];

        $notes = self::translated($version['release_notes'] ?? null);
        if ($notes !== '') {
            $parts[] = '<p style="' . self::CSS['p'] . '"><strong>Release Notes</strong></p>';
            $parts[] = $this->renderNotes($notes);
        }

        $compat = [];
        foreach (self::arr($version['compatibility'] ?? null) as $app => $range) {
            $appName = self::APP_NAMES[$app] ?? null;
            if ($appName === null) {
                continue;
            }

            $range = self::arr($range);
            $min = self::str($range['min'] ?? null);
            $max = self::str($range['max'] ?? null);
            if ($min === '' && $max === '') {
                continue;
            }

            $compat[] = $max === '*' || $max === '' ? $appName . ' ' . $min . ' and later' : $appName . ' ' . $min . ' – ' . $max;
        }

        if ($compat !== []) {
            $parts[] = '<p style="' . self::CSS['p'] . '"><strong>Compatibility</strong></p>';
            $parts[] = '<p style="' . self::CSS['p'] . '">' . e(implode('; ', $compat)) . '</p>';
        }

        $file = self::arr($version['file'] ?? null);
        $downloadUrl = self::str($file['url'] ?? null);
        if ($downloadUrl !== '') {
            $path = parse_url($downloadUrl, PHP_URL_PATH);
            $filename = is_string($path) === true ? basename($path) : 'Download';
            $size = self::int($file['size'] ?? null, 0);
            $sizeText = $size > 0 ? ' (' . e($this->formatSize($size)) . ')' : '';
            $parts[] = '<p style="' . self::CSS['p'] . '"><strong>Download</strong></p>';
            $parts[] = '<p style="' . self::CSS['p'] . '"><a href="' . e($downloadUrl) . '" rel="noopener">' . e($filename) . '</a>' . $sizeText . '</p>';
        }

        return implode('', $parts);
    }

    private function renderNotes(string $notes): string
    {
        if (str_contains($notes, '<') === true) {
            $body = parseHtmlFragment($notes)?->querySelector('body');
            if ($body !== null) {
                return $this->cleanNotesHtml($body);
            }
        }

        $parts = preg_split(self::LINK_REGEX, $notes, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return '<p style="' . self::CSS['p'] . '">' . nl2br(e($notes)) . '</p>';
        }

        $html = '';
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $html .= '<a href="' . e($part) . '" rel="noopener">' . e($part) . '</a>';
            } else {
                $html .= e($part);
            }
        }

        return '<p style="' . self::CSS['p'] . '">' . nl2br($html) . '</p>';
    }

    private function cleanNotesHtml(\Dom\Element $body): string
    {
        foreach ($body->querySelectorAll('script, style, noscript, iframe') as $junk) {
            $junk->remove();
        }

        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            $cleaned = preg_replace(self::OUTGOING_REGEX, '', $href);
            $href = is_string($cleaned) === true ? urldecode($cleaned) : $href;
            if ($href !== '') {
                $link->setAttribute('href', $href);
            }
            $link->setAttribute('rel', 'noopener');
        }

        foreach ($body->querySelectorAll('*') as $element) {
            $element->removeAttribute('class');
            $element->removeAttribute('id');

            $style = match ($element->localName) {
                'p' => self::CSS['p'],
                'ul' => self::CSS['ul'],
                'ol' => self::CSS['ol'],
                'li' => self::CSS['li'],
                'code', 'pre' => self::CSS['code'],
                default => '',
            };

            if ($style !== '') {
                $element->setAttribute('style', $style);
            } else {
                $element->removeAttribute('style');
            }
        }

        return break_annoying_html_tags($body->innerHTML);
    }

    private function formatSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $index = max(0, min((int) floor(log(max(1, $bytes), 1024)), count($units) - 1));
        $value = $bytes / (1024 ** $index);

        return number_format($value, $index === 0 ? 0 : 2, '.', '') . ' ' . $units[$index];
    }

    private function versionsUrl(string $slug): string
    {
        return self::URI . 'en-US/firefox/addon/' . rawurlencode($slug) . '/versions/';
    }

    /**
     * @return array<array-key, mixed>
     */
    private function fetchJson(string $url): array
    {
        try {
            $data = Json::decode(getContents($url, ['Accept: application/json']));
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON response from AMO API: ' . $e->getMessage());
        }

        if (is_array($data) === false) {
            throwServerException('Unexpected response structure from AMO API');
        }

        return $data;
    }

    public function getURI(): string
    {
        $id = trim((string) $this->getInput('id'));
        if ($id !== '') {
            return $this->versionsUrl($id);
        }

        return parent::getURI();
    }

    public function getName(): string
    {
        if ($this->feedName !== '') {
            return $this->feedName . ' - Firefox Add-on';
        }

        return parent::getName();
    }

    public function getIcon(): string
    {
        if ($this->feedIcon !== '') {
            return $this->feedIcon;
        }

        return parent::getIcon();
    }

    private static function translated(mixed $value): string
    {
        if (is_string($value) === true) {
            return $value;
        }

        if (is_array($value) === false) {
            return '';
        }

        $preferred = $value['en-US'] ?? null;
        if (is_string($preferred) === true) {
            return $preferred;
        }

        foreach ($value as $item) {
            if (is_string($item) === true) {
                return $item;
            }
        }

        return '';
    }

    private static function str(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }

    private static function int(mixed $value, int $default): int
    {
        if (is_int($value) === true) {
            return $value;
        }

        return is_string($value) === true && is_numeric($value) === true ? (int) $value : $default;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }
}
