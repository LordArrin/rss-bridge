<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function is_safe_uri;
use function strip_invisible_unicode;
use function urljoin;

final class ASRockSupportBridge extends BridgeAbstract
{
    public const NAME = 'ASRock Support';
    public const URI = 'https://www.asrock.com/';
    public const DESCRIPTION = 'Returns BIOS or driver updates for ASRock products';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 14400;

    private const array VALID_TYPES = ['bios', 'driver'];
    private const array BLOCK_TAGS = ['p', 'div', 'li', 'tr', 'ul', 'ol', 'table'];

    private const array CSS = [
        'item' => 'font-family:sans-serif;line-height:1.6;color:inherit',
        'p' => 'margin:8px 0',
        'text' => 'margin:8px 0',
        'warning' => 'margin:8px 0;padding:4px 0 4px 12px;border-left:4px solid #cf222e',
        'label' => 'font-weight:bold;color:inherit',
        'link' => 'color:#0071bc;text-decoration:none;font-weight:500',
        'download' => 'display:inline-block;margin-top:10px;padding:8px 16px;background:#0071bc;color:#fff;text-decoration:none;border-radius:4px;font-weight:500',
    ];

    private const array HEADER_ALIASES = [
        'version' => 'version',
        'date' => 'date',
        'size' => 'size',
        'update method' => 'method',
        'description' => 'description',
        'os' => 'os',
        'download' => 'download',
    ];

    public const PARAMETERS = [
        '' => [
            'url' => [
                'name' => 'Product page URL',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'https://www.asrock.com/MB/Intel/B760M%20Pro%20RS/index.asp',
                'title' => 'Product page on any asrock.com host (www, pg, ...); index.asp, a trailing slash and hash fragments are all optional',
            ],
            'source' => [
                'name' => 'Section',
                'type' => 'list',
                'values' => [
                    'BIOS' => 'bios',
                    'Drivers' => 'driver',
                ],
                'required' => true,
                'defaultValue' => 'bios',
                'title' => 'BIOS updates or driver downloads',
            ],
            'hide_download_button' => [
                'name' => 'Hide download button',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Hide the download button from feed items',
            ],
        ],
        'global' => [
            'proxy_profile' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Trawl' => 'trawl',
                ],
                'required' => true,
                'defaultValue' => 'trawl',
            ],
        ],
    ];

    /** @var array{model: string, base: string}|null */
    private ?array $productInfo = null;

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

        return $info['model'] . ($this->getSource() === 'bios' ? ' (BIOS)' : ' (Drivers)');
    }

    public function getURI(): string
    {
        $info = $this->getProductInfo();
        if ($info === null) {
            return parent::getURI();
        }

        return $this->itemUri($info, $this->getSource());
    }

    public function collectData(): void
    {
        $info = $this->getProductInfo();
        if ($info === null) {
            throwClientException('Invalid URL. Expected a product page on asrock.com, e.g. https://www.asrock.com/MB/Intel/B760M%20Pro%20RS/index.asp');
        }

        $profile = (string) $this->getInput('proxy_profile');
        if ($profile === '') {
            $profile = 'trawl';
        }

        $hideDownload = (bool) $this->getInput('hide_download_button');
        $source = $this->getSource();
        $pageUrl = $info['base'] . ($source === 'bios' ? 'BIOS.html' : 'Download.html');

        $html = getProtectedContents($pageUrl, $profile, ['cache_ttl' => self::CACHE_TIMEOUT]);
        if ($html === '') {
            throwServerException('Empty response from ' . $pageUrl);
        }

        $items = [];
        foreach ($this->parseTables(parseHtmlDocument($html), $pageUrl, $source) as $row) {
            $items[] = $this->buildFeedItem($row, $info, $hideDownload);
        }

        if ($items === []) {
            throwServerException('No items found. The site layout may have changed.');
        }

        usort($items, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));

        $this->items = $items;
    }

    private function getSource(): string
    {
        $source = (string) $this->getInput('source');

        return in_array($source, self::VALID_TYPES, true) === true ? $source : 'bios';
    }

    /**
     * @return array{model: string, base: string}|null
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
        if ($host !== 'asrock.com' && str_ends_with($host, '.asrock.com') === false) {
            return null;
        }

        $path = $this->encodeSpaces($parts['path']);
        $segments = array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));

        $last = array_last($segments);
        if ($last !== null && preg_match('/\.(asp|aspx|html?)$/i', $last) === 1) {
            array_pop($segments);
        }

        if (count($segments) < 2) {
            return null;
        }

        $model = rawurldecode(array_last($segments) ?? '');
        if ($model === '') {
            return null;
        }

        $this->productInfo = [
            'model' => $model,
            'base' => 'https://' . $host . '/' . implode('/', $segments) . '/',
        ];

        return $this->productInfo;
    }

    /**
     * @param array{model: string, base: string} $info
     */
    private function itemUri(array $info, string $type): string
    {
        return $info['base'] . 'index.asp#' . ($type === 'bios' ? 'BIOS' : 'Download');
    }

    private function encodeSpaces(string $url): string
    {
        return str_replace(' ', '%20', $url);
    }

    /**
     * @return list<array{type: string, title: string, description: string, os: string, size: string, method: string, date: string, sha256: string, download: string}>
     */
    private function parseTables(\Dom\HTMLDocument $dom, string $pageUrl, string $type): array
    {
        $rows = [];

        foreach ($dom->querySelectorAll('table') as $table) {
            foreach ($this->parseTable($table, $pageUrl, $type) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return list<array{type: string, title: string, description: string, os: string, size: string, method: string, date: string, sha256: string, download: string}>
     */
    private function parseTable(\Dom\Element $table, string $pageUrl, string $type): array
    {
        $rows = [];
        foreach ($table->querySelectorAll('tr') as $row) {
            $rows[] = $row;
        }

        $map = [];
        $offset = 0;
        foreach ($rows as $index => $row) {
            $map = $this->mapHeaders($row);
            if ($map !== []) {
                $offset = $index + 1;
                break;
            }
        }

        if ($map === [] || isset($map['description']) === false) {
            return [];
        }

        $tableType = isset($map['version']) === true ? 'bios' : 'driver';
        if ($tableType !== $type) {
            return [];
        }

        $items = [];
        foreach (array_slice($rows, $offset) as $row) {
            if ($row->querySelector('th') !== null) {
                continue;
            }

            $cells = $this->cells($row);
            $descriptionCell = $this->cell($cells, $map, 'description');
            if ($descriptionCell === null) {
                continue;
            }

            $description = $this->parseDescription($descriptionCell, $pageUrl);
            if ($description['lines'] === []) {
                continue;
            }

            $title = $tableType === 'bios' ? $this->cellText($cells, $map, 'version') : $description['lines'][0]['text'];
            if ($title === '') {
                continue;
            }

            $items[] = [
                'type' => $tableType,
                'title' => $title,
                'description' => $this->descriptionHtml($description['lines']),
                'os' => $this->joinList($this->cellText($cells, $map, 'os', ', ')),
                'size' => $this->cellText($cells, $map, 'size'),
                'method' => $this->cellText($cells, $map, 'method'),
                'date' => $this->cellText($cells, $map, 'date'),
                'sha256' => $description['sha256'],
                'download' => $this->downloadUrl($row, $pageUrl),
            ];
        }

        return $items;
    }

    /**
     * @return array<string, int>
     */
    private function mapHeaders(\Dom\Element $row): array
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
            if (isset(self::HEADER_ALIASES[$label]) === true) {
                $map[self::HEADER_ALIASES[$label]] = $index;
            }

            $span = (int) ($cell->getAttribute('colspan') ?? '1');
            $index += $span > 0 ? $span : 1;
        }

        return isset($map['description']) === true && (isset($map['date']) === true || isset($map['version']) === true) ? $map : [];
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
    private function cellText(array $cells, array $map, string $key, string $separator = ' '): string
    {
        $cell = $this->cell($cells, $map, $key);

        return $cell !== null ? $this->collapse($this->textOf($cell, $separator)) : '';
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
        return trim(preg_replace('/(?:\s*,\s*)+/', ', ', $text) ?? $text, ', ');
    }

    /**
     * Split a description cell into styled lines without serialising it to a string first.
     *
     * @return array{lines: list<array{html: string, text: string, warning: bool}>, sha256: string}
     */
    private function parseDescription(\Dom\Element $cell, string $pageUrl): array
    {
        $this->prepareCell($cell, $pageUrl);

        $tokens = [];
        foreach ($cell->childNodes as $child) {
            foreach ($this->flatten($child) as $token) {
                $tokens[] = $token;
            }
        }

        $lines = $this->groupLines($tokens);

        $plain = '';
        foreach ($lines as $line) {
            $plain .= $line['text'] . ' ';
        }

        $sha256 = preg_match('/SHA256:\s*([0-9a-fA-F]{64})/i', $plain, $matches) === 1 ? strtolower($matches[1]) : '';

        $kept = [];
        foreach ($lines as $line) {
            if (preg_match('/^SHA256\s*:/i', $line['text']) === 1 || preg_match('/^[0-9a-fA-F]{64}$/', $line['text']) === 1) {
                continue;
            }

            $kept[] = $line;
        }

        return ['lines' => $kept, 'sha256' => $sha256];
    }

    private function prepareCell(\Dom\Element $cell, string $pageUrl): void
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
            $href = $this->encodeSpaces(trim($link->getAttribute('href') ?? ''));
            if ($href === '' || str_starts_with($href, '#') === true || is_safe_uri($href) === false) {
                $link->removeAttribute('href');
                continue;
            }

            $link->setAttribute('href', urljoin($pageUrl, $href));
            $link->setAttribute('style', self::CSS['link']);
            $link->setAttribute('target', '_blank');
            $link->setAttribute('rel', 'noopener noreferrer');
        }
    }

    /**
     * @return list<array{break: bool, plain: bool, html: string, text: string}>
     */
    private function flatten(\Dom\Node $node): array
    {
        if ($node instanceof \Dom\Text) {
            $text = $node->textContent ?? '';

            return [['break' => false, 'plain' => true, 'html' => e($text), 'text' => $text]];
        }

        if ($node instanceof \Dom\Element === false) {
            return [];
        }

        if ($node->localName === 'br') {
            return [['break' => true, 'plain' => false, 'html' => '', 'text' => '']];
        }

        if (in_array($node->localName, self::BLOCK_TAGS, true) === false) {
            return [['break' => false, 'plain' => false, 'html' => $node->outerHTML, 'text' => $node->textContent ?? '']];
        }

        $tokens = [];
        foreach ($node->childNodes as $child) {
            foreach ($this->flatten($child) as $token) {
                $tokens[] = $token;
            }
        }

        $tokens[] = ['break' => true, 'plain' => false, 'html' => '', 'text' => ''];

        return $tokens;
    }

    /**
     * @param list<array{break: bool, plain: bool, html: string, text: string}> $tokens
     * @return list<array{html: string, text: string, warning: bool}>
     */
    private function groupLines(array $tokens): array
    {
        $lines = [];
        $html = '';
        $text = '';
        $warning = false;
        $atStart = true;

        foreach ($tokens as $token) {
            if ($token['break'] === true) {
                if (trim($text) !== '') {
                    $lines[] = ['html' => trim($html), 'text' => $this->collapse($text), 'warning' => $warning];
                }

                $html = '';
                $text = '';
                $warning = false;
                $atStart = true;
                continue;
            }

            $piece = $token['text'];
            $markup = $token['html'];

            if ($atStart === true && trim($piece) !== '') {
                $atStart = false;
                $trimmed = ltrim($piece);
                if (str_starts_with($trimmed, '*') === true) {
                    $warning = true;
                    $piece = ltrim(ltrim($trimmed, '*'));
                    if ($token['plain'] === true) {
                        $markup = e($piece);
                    }
                }
            }

            $html .= $markup;
            $text .= $piece;
        }

        if (trim($text) !== '') {
            $lines[] = ['html' => trim($html), 'text' => $this->collapse($text), 'warning' => $warning];
        }

        return $lines;
    }

    /**
     * @param list<array{html: string, text: string, warning: bool}> $lines
     */
    private function descriptionHtml(array $lines): string
    {
        $html = '';
        $buffer = [];
        $bufferWarning = false;

        foreach ($lines as $line) {
            if ($buffer !== [] && $line['warning'] !== $bufferWarning) {
                $html .= $this->descriptionBlock($buffer, $bufferWarning);
                $buffer = [];
            }

            $buffer[] = $line['html'];
            $bufferWarning = $line['warning'];
        }

        if ($buffer !== []) {
            $html .= $this->descriptionBlock($buffer, $bufferWarning);
        }

        return break_annoying_html_tags($html);
    }

    /**
     * @param list<string> $lines
     */
    private function descriptionBlock(array $lines, bool $warning): string
    {
        $style = $warning === true ? self::CSS['warning'] : self::CSS['text'];

        return sprintf('<div style="%s">%s</div>', $style, implode('<br>', $lines));
    }

    private function downloadUrl(\Dom\Element $row, string $pageUrl): string
    {
        $fallback = '';

        foreach ($row->querySelectorAll('a[href]') as $link) {
            $href = $this->encodeSpaces(trim($link->getAttribute('href') ?? ''));
            if ($href === '' || is_safe_uri($href) === false) {
                continue;
            }

            $lower = strtolower($href);
            if (str_contains($lower, 'asrockchina') === true || str_starts_with($lower, 'ftp:') === true) {
                continue;
            }

            if (str_starts_with($lower, 'https://download.asrock.com/') === true || str_starts_with($lower, 'http://download.asrock.com/') === true) {
                return $href;
            }

            if ($fallback === '' && preg_match('/\.(zip|rar|7z|exe|pdf)(\?|$)/i', $href) === 1) {
                $fallback = urljoin($pageUrl, $href);
            }
        }

        return $fallback;
    }

    private function parseDate(string $date): ?int
    {
        if ($date === '') {
            return null;
        }

        $normalized = str_replace('/', '-', $date);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-n-j', $normalized, new \DateTimeZone('UTC'));
        $timestamp = $parsed !== false ? $parsed->getTimestamp() : strtotime($date);

        if ($timestamp === false || $timestamp <= 0 || $timestamp > time() + 86400 * 365) {
            return null;
        }

        return $timestamp;
    }

    private function render(string $label, string $value): string
    {
        if ($value === '') {
            return '';
        }

        return sprintf('<p style="%s"><span style="%s">%s:</span> %s</p>', self::CSS['p'], self::CSS['label'], e($label), e($value));
    }

    private function renderDescription(string $html): string
    {
        if ($html === '') {
            return '';
        }

        return sprintf('<p style="%s"><span style="%s">Description:</span></p>%s', self::CSS['p'], self::CSS['label'], $html);
    }

    /**
     * @param array{type: string, title: string, description: string, os: string, size: string, method: string, date: string, sha256: string, download: string} $data
     * @param array{model: string, base: string} $info
     * @return array<string, mixed>
     */
    private function buildFeedItem(array $data, array $info, bool $hideDownload): array
    {
        $content = '<div style="' . self::CSS['item'] . '">';
        $content .= $this->renderDescription($data['description']);
        $content .= $this->render('Update method', $data['method']);
        $content .= $this->render('OS', $data['os']);
        $content .= $this->render('Size', $data['size']);
        $content .= $this->render('SHA256', $data['sha256']);

        if ($hideDownload === false && $data['download'] !== '') {
            $content .= sprintf(
                '<p style="%s"><a href="%s" style="%s" target="_blank" rel="noopener noreferrer">Download</a></p>',
                self::CSS['p'],
                e($data['download']),
                self::CSS['download']
            );
        }

        $content .= '</div>';

        $discriminator = $data['download'] !== '' ? $data['download'] : $data['title'];
        $item = [
            'title' => ($data['type'] === 'bios' ? '[BIOS] ' : '[Drivers] ') . $data['title'],
            'uri' => $this->itemUri($info, $data['type']),
            'content' => $content,
            'uid' => $info['model'] . '|' . $data['type'] . '|' . $data['title'] . '|' . $data['os'] . '|' . $discriminator,
        ];

        $timestamp = $this->parseDate($data['date']);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }
}
