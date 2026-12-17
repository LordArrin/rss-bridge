<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function is_safe_uri;
use function strip_invisible_unicode;
use function urljoin;

final class GigabyteSupportBridge extends BridgeAbstract
{
    public const NAME = 'Gigabyte Support';
    public const URI = 'https://www.gigabyte.com/';
    public const DESCRIPTION = 'Returns BIOS and drivers updates for Gigabyte products';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 14400;

    private const array VALID_TYPES = ['driver', 'bios'];
    private const array HEADERS = ['description', 'version', 'os', 'size', 'date'];
    private const array BLOCK_TAGS = ['p', 'div', 'li', 'tr', 'ul', 'ol', 'table'];
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    private const array CSS = [
        'item' => 'font-family:sans-serif;line-height:1.6;color:inherit',
        'p' => 'margin:8px 0',
        'link' => 'color:#ff6600;text-decoration:none;font-weight:500',
        'label' => 'font-weight:bold;color:inherit',
        'download' => 'display:inline-block;margin-top:10px;padding:8px 16px;background:#ff6600;color:#fff;text-decoration:none;border-radius:4px;font-weight:500',
    ];

    public const PARAMETERS = [
        '' => [
            'url' => [
                'name' => 'Support page URL',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'https://www.gigabyte.com/Motherboard/B760M-H-DDR4-rev-10/support#Support-Bios',
                'title' => 'Full URL of the product support page on gigabyte.com (hash fragments like #Support-Bios or #Support-Driver are supported)',
            ],
            'hide_download_button' => [
                'name' => 'Hide download button',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Hide the download button from feed items',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    /** @var array{product: string, category: string, fragment: string}|null */
    private ?array $productInfo = null;

    private string $productName = '';

    public function getIcon(): string
    {
        return self::URI . 'favicon.ico';
    }

    public function getName(): string
    {
        $info = $this->getProductInfo();
        if ($info === null) {
            return parent::getName();
        }

        $name = $this->productName !== '' ? $this->productName : str_replace('-', ' ', $info['product']);
        $type = $this->fragmentType($info);

        return $type !== null ? $name . ' (' . ($type === 'bios' ? 'BIOS' : ucfirst($type)) . ')' : $name;
    }

    public function getURI(): string
    {
        $info = $this->getProductInfo();
        if ($info === null) {
            return parent::getURI();
        }

        return $this->itemUri($info);
    }

    public function collectData(): void
    {
        $info = $this->getProductInfo();
        if ($info === null) {
            throwClientException('Invalid URL format. Expected: https://www.gigabyte.com/Category/Product-ID/support');
        }

        $url = $this->supportUrl($info);
        $dom = $this->fetchPageDom($url);
        $this->productName = $this->extractProductName($dom);

        $hideDownload = (bool) $this->getInput('hide_download_button');
        $types = $this->requestedTypes($info);
        $items = [];

        foreach ($this->parseSections($dom, $url) as $row) {
            if (in_array($row['type'], $types, true) === true) {
                $items[] = $this->buildFeedItem($row, $info, $hideDownload);
            }
        }

        if ($items === []) {
            throwServerException('No items found. The site layout may have changed.');
        }

        usort($items, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));

        $this->items = $items;
    }

    /**
     * @return array{product: string, category: string, fragment: string}|null
     */
    private function getProductInfo(): ?array
    {
        if ($this->productInfo !== null) {
            return $this->productInfo;
        }

        $url = trim((string) $this->getInput('url'));
        if ($url === '') {
            return null;
        }

        if (str_contains($url, '://') === false) {
            $url = 'https://' . ltrim($url, '/');
        }

        $parts = parse_url($url);
        if ($parts === false || isset($parts['host'], $parts['path']) === false) {
            return null;
        }

        $host = strtolower($parts['host']);
        if ($host !== 'gigabyte.com' && str_ends_with($host, '.gigabyte.com') === false) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', trim($parts['path'], '/')), static fn(string $s): bool => $s !== ''));

        $last = array_last($segments);
        if ($last !== null && strtolower($last) === 'support') {
            array_pop($segments);
        }

        if (count($segments) < 2) {
            return null;
        }

        $product = array_pop($segments) ?? '';
        $category = array_pop($segments) ?? '';

        $this->productInfo = [
            'product' => $product,
            'category' => $category,
            'fragment' => $parts['fragment'] ?? '',
        ];

        return $this->productInfo;
    }

    /**
     * @param array{product: string, category: string, fragment: string} $info
     */
    private function supportUrl(array $info): string
    {
        return self::URI . $info['category'] . '/' . $info['product'] . '/support';
    }

    /**
     * @param array{product: string, category: string, fragment: string} $info
     */
    private function itemUri(array $info): string
    {
        $uri = $this->supportUrl($info);
        return $info['fragment'] !== '' ? $uri . '#' . $info['fragment'] : $uri;
    }

    /**
     * @param array{product: string, category: string, fragment: string} $info
     */
    private function fragmentType(array $info): ?string
    {
        $fragment = strtolower(preg_replace('/^support-/i', '', $info['fragment']) ?? '');
        return in_array($fragment, self::VALID_TYPES, true) === true ? $fragment : null;
    }

    /**
     * @param array{product: string, category: string, fragment: string} $info
     * @return list<string>
     */
    private function requestedTypes(array $info): array
    {
        $type = $this->fragmentType($info);
        return $type !== null ? [$type] : self::VALID_TYPES;
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    /**
     * @param list<string> $headers
     */
    private function fetchContents(string $url, array $headers = [], int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url, $headers);
        }

        return getProtectedContents($url, $profile, [
            'headers' => $headers,
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    private function fetchPageDom(string $url): \Dom\HTMLDocument
    {
        $html = $this->fetchContents($url);
        if ($html === '') {
            throwServerException('Empty response from ' . $url);
        }

        try {
            return parseHtmlDocument($html);
        } catch (\Throwable) {
            return parseHtmlDocument($this->tidyHtml($html));
        }
    }

    private function tidyHtml(string $html): string
    {
        $tidy = new \tidy();
        $tidy->parseString($html, ['clean' => true, 'output-xhtml' => true, 'wrap' => 0, 'drop-empty-elements' => false], 'utf8');
        $tidy->cleanRepair();

        return $tidy->value ?? '';
    }

    private function extractProductName(\Dom\HTMLDocument $dom): string
    {
        foreach (['.model-base-info-title', '[class*="model-base-info-title"]', 'h1.title', 'h1'] as $selector) {
            $name = trim($dom->querySelector($selector)->textContent ?? '');
            if ($name !== '') {
                return strip_invisible_unicode($name);
            }
        }

        return '';
    }

    /**
     * @return list<array{type: string, category: string, description: string, descriptionText: string, version: string, os: string, size: string, date: string, download: string}>
     */
    private function parseSections(\Dom\HTMLDocument $dom, string $baseUrl): array
    {
        $items = [];
        $category = '';

        foreach ($dom->querySelectorAll('h2, table') as $node) {
            if ($node->localName === 'h2') {
                $heading = trim($node->textContent ?? '');
                if ($heading !== '') {
                    $category = $heading;
                }
                continue;
            }

            if ($category === '') {
                continue;
            }

            foreach ($this->parseTable($node, $category, $baseUrl) as $row) {
                $items[] = $row;
            }
        }

        return $items;
    }

    /**
     * @return list<array{type: string, category: string, description: string, descriptionText: string, version: string, os: string, size: string, date: string, download: string}>
     */
    private function parseTable(\Dom\Element $table, string $category, string $baseUrl): array
    {
        $rows = [];
        foreach ($table->querySelectorAll('tr') as $row) {
            $rows[] = $row;
        }

        $map = [];
        $offset = 0;
        foreach ($rows as $index => $row) {
            $map = $this->mapHeaderRow($row);
            if ($map !== []) {
                $offset = $index + 1;
                break;
            }
        }

        if ($map === []) {
            $this->logger?->warning(sprintf('gigabyte: no recognised header row in a table under "%s"', $category));
            return [];
        }

        $type = strtolower($category) === 'bios' ? 'bios' : 'driver';
        $items = [];

        foreach (array_slice($rows, $offset) as $row) {
            if ($row->querySelector('th') !== null) {
                continue;
            }

            $cells = $this->cells($row);
            $descriptionCell = $this->cell($cells, $map, 'description');
            $versionCell = $this->cell($cells, $map, 'version');
            if ($descriptionCell === null || $versionCell === null) {
                continue;
            }

            $descriptionText = $this->collapse($this->textOf($descriptionCell, ' '));
            if ($descriptionText === '') {
                continue;
            }

            $download = $this->downloadUrl($row, $baseUrl);

            $items[] = [
                'type' => $type,
                'category' => $category,
                'description' => $this->descriptionHtml($descriptionCell, $baseUrl),
                'descriptionText' => $descriptionText,
                'version' => $this->collapse($this->textOf($versionCell, ' ')),
                'os' => $this->joinList($this->cellValue($cells, $map, 'os', ', ')),
                'size' => $this->collapse($this->cellValue($cells, $map, 'size', ' ')),
                'date' => $this->collapse($this->cellValue($cells, $map, 'date', ' ')),
                'download' => $download,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, int>
     */
    private function mapHeaderRow(\Dom\Element $row): array
    {
        $cells = [];
        foreach ($row->querySelectorAll('th') as $cell) {
            $cells[] = $cell;
        }

        if ($cells === []) {
            $cells = $this->cells($row);
        }

        $map = [];
        $index = 0;
        foreach ($cells as $cell) {
            $label = $this->headerLabel($this->textOf($cell, ' '));
            if (in_array($label, self::HEADERS, true) === true) {
                $map[$label] = $index;
            }

            $span = (int) ($cell->getAttribute('colspan') ?? '1');
            $index += $span > 0 ? $span : 1;
        }

        return isset($map['description'], $map['version']) === true ? $map : [];
    }

    private function headerLabel(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)) ?? '');
    }

    /**
     * @return list<\Dom\Element>
     */
    private function cells(\Dom\Element $row): array
    {
        $cells = [];
        foreach ($row->querySelectorAll('td') as $cell) {
            $cells[] = $cell;
        }

        return $cells;
    }

    /**
     * @param list<\Dom\Element> $cells
     * @param array<string, int> $map
     */
    private function cell(array $cells, array $map, string $key): ?\Dom\Element
    {
        $index = $map[$key] ?? null;
        return $index !== null ? ($cells[$index] ?? null) : null;
    }

    /**
     * @param list<\Dom\Element> $cells
     * @param array<string, int> $map
     */
    private function cellValue(array $cells, array $map, string $key, string $separator): string
    {
        $cell = $this->cell($cells, $map, $key);
        return $cell !== null ? $this->textOf($cell, $separator) : '';
    }

    private function textOf(\Dom\Node $node, string $separator): string
    {
        if ($node instanceof \Dom\Text) {
            return $node->textContent ?? '';
        }

        if ($node instanceof \Dom\Element === false) {
            return '';
        }

        if ($node->localName === 'br') {
            return $separator;
        }

        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->textOf($child, $separator);
        }

        if (in_array($node->localName, self::BLOCK_TAGS, true) === true) {
            $text .= $separator;
        }

        return $text;
    }

    private function collapse(string $text): string
    {
        return strip_invisible_unicode(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    }

    private function joinList(string $text): string
    {
        $collapsed = $this->collapse($text);
        return trim(preg_replace('/(?:\s*,\s*)+/', ', ', $collapsed) ?? $collapsed, ', ');
    }

    private function descriptionHtml(\Dom\Element $cell, string $baseUrl): string
    {
        foreach ($cell->querySelectorAll('*') as $element) {
            $isLink = $element->localName === 'a';
            $names = [];
            foreach ($element->attributes as $attribute) {
                if ($isLink === true && strtolower($attribute->name) === 'href') {
                    continue;
                }
                $names[] = $attribute->name;
            }

            foreach ($names as $name) {
                $element->removeAttribute($name);
            }
        }

        foreach ($cell->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href === '' || is_safe_uri($href) === false) {
                $link->removeAttribute('href');
                continue;
            }

            $link->setAttribute('href', urljoin($baseUrl, $href));
            $link->setAttribute('style', self::CSS['link']);
            $link->setAttribute('target', '_blank');
            $link->setAttribute('rel', 'noopener noreferrer');
        }

        $first = $cell->firstChild;
        while ($first instanceof \Dom\Element && $first->localName === 'br') {
            $first->remove();
            $first = $cell->firstChild;
        }

        return break_annoying_html_tags($cell->innerHTML);
    }

    private function downloadUrl(\Dom\Element $row, string $baseUrl): string
    {
        foreach ($row->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href === '' || is_safe_uri($href) === false) {
                continue;
            }

            $lower = strtolower($href);
            if (str_contains($lower, 'download.gigabyte.com') === true || str_contains($lower, '.zip') === true) {
                return urljoin($baseUrl, $href);
            }
        }

        return '';
    }

    private function parseDate(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!M j, Y', $value, new \DateTimeZone('UTC'));
        $timestamp = $date !== false ? $date->getTimestamp() : strtotime($value);

        if ($timestamp === false || $timestamp <= 0 || $timestamp > time() + 86400 * 365) {
            return null;
        }

        return $timestamp;
    }

    private function renderText(string $label, string $value): string
    {
        return $value !== '' ? $this->renderRow($label, e($value), ' ') : '';
    }

    private function renderHtml(string $label, string $html): string
    {
        return trim($html) !== '' ? $this->renderRow($label, $html, '<br>') : '';
    }

    private function renderRow(string $label, string $value, string $separator): string
    {
        return sprintf('<p style="%s"><span style="%s">%s:</span>%s%s</p>', self::CSS['p'], self::CSS['label'], e($label), $separator, $value);
    }

    /**
     * @param array{type: string, category: string, description: string, descriptionText: string, version: string, os: string, size: string, date: string, download: string} $data
     * @param array{product: string, category: string, fragment: string} $info
     * @return array<string, mixed>
     */
    private function buildFeedItem(array $data, array $info, bool $hideDownload): array
    {
        if ($data['type'] === 'bios') {
            $title = sprintf('[%s] %s', $data['category'], $data['version']);
        } else {
            $text = preg_replace('/Checksum\s*:\s*\S+/i', '', $data['descriptionText']) ?? $data['descriptionText'];
            $title = sprintf('[%s] %s', $data['category'], $this->collapse($text));
            if ($data['version'] !== '') {
                $title .= ' - ' . $data['version'];
            }
        }

        $content = '<div style="' . self::CSS['item'] . '">';
        $content .= $this->renderHtml('Description', $data['description']);
        $content .= $this->renderText('OS', $data['os']);
        $content .= $this->renderText('Size', $data['size']);

        if ($hideDownload === false && $data['download'] !== '') {
            $content .= sprintf(
                '<p style="%s"><a href="%s" style="%s" target="_blank" rel="noopener noreferrer">Download</a></p>',
                self::CSS['p'],
                e($data['download']),
                self::CSS['download']
            );
        }

        $content .= '</div>';

        $discriminator = $data['download'] !== '' ? $data['download'] : $data['descriptionText'];
        $item = [
            'title' => $title,
            'uri' => $this->itemUri($info),
            'content' => $content,
            'uid' => $data['type'] . '|' . $data['category'] . '|' . $data['version'] . '|' . $data['os'] . '|' . $discriminator,
        ];

        $timestamp = $this->parseDate($data['date']);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }
}
