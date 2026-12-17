<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;

final class MSISupportBridge extends BridgeAbstract
{
    public const NAME = 'MSI Support';
    public const URI = 'https://www.msi.com/';
    public const DESCRIPTION = 'Returns BIOS, drivers, manuals, and utilities updates for MSI products via internal API';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 14400;
    public const array VALID_TYPES = ['bios', 'driver', 'manual', 'utility'];

    public const PARAMETERS = [
        [
            'url' => [
                'name' => 'Support page URL',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'https://www.msi.com/Motherboard/MPG-Z790I-EDGE-WIFI/support#bios',
                'title' => 'Full URL of the product support page on msi.com (hash fragments like #bios or #utility are supported)'
            ],
            'hide_download_button' => [
                'name' => 'Hide download button',
                'type' => 'checkbox',
                'title' => 'Check this box to hide the download button from feed items'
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
            ]
        ]
    ];

    private const array CSS = [
        'item'     => 'font-family:sans-serif;line-height:1.6',
        'p'        => 'margin:8px 0',
        'link'     => 'color:#cc0000;text-decoration:none;font-weight:500',
        'label'    => 'font-weight:bold',
        'download' => 'display:inline-block;margin-top:10px;padding:8px 16px;background:#cc0000;color:#fff;text-decoration:none;border-radius:4px;font-weight:500',
    ];

    private const array HEADERS = [
        'Referer: https://www.msi.com/',
    ];

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    /** @var array{product: string, category: string, fragment: string, sub_product: string}|null */
    private ?array $productInfo = null;

    /** @var array<string, array<string, list<array<string, mixed>>>|null> */
    private array $apiCache = [];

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

        $displayName = $info['sub_product'] !== '' ? $info['sub_product'] : $info['product'];
        $name = str_replace('-', ' ', $displayName);

        if ($info['fragment'] !== '') {
            $fragmentName = strtolower($info['fragment']) === 'bios' ? 'BIOS' : ucfirst($info['fragment']);
            $name .= ' (' . $fragmentName . ')';
        }

        return $name;
    }

    public function getURI(): string
    {
        $url = (string) $this->getInput('url');
        if ($url === '') {
            return parent::getURI();
        }
        return $url;
    }

    /**
     * @return array{product: string, category: string, fragment: string, sub_product: string}|null
     */
    private function getProductInfo(): ?array
    {
        if ($this->productInfo !== null) {
            return $this->productInfo;
        }

        $url = (string) $this->getInput('url');
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parsedUrl = parse_url($url);
        if ($parsedUrl === false) {
            return null;
        }

        $segments = array_values(array_filter(
            explode('/', trim($parsedUrl['path'] ?? '', '/')),
            fn(string $s): bool => $s !== ''
        ));

        if (array_last($segments) === 'support') {
            array_pop($segments);
        }

        if (count($segments) < 2) {
            return null;
        }

        $product = array_pop($segments);
        $category = array_pop($segments);

        $subProduct = '';
        if (isset($parsedUrl['query']) === true && $parsedUrl['query'] !== '') {
            $queryParams = [];
            parse_str($parsedUrl['query'], $queryParams);
            if (is_scalar($queryParams['sub_product'] ?? null) === true && (string) $queryParams['sub_product'] !== '') {
                $subProduct = (string) $queryParams['sub_product'];
            }
        }

        $this->productInfo = [
            'product'     => $product,
            'category'    => $category,
            'fragment'    => (string) ($parsedUrl['fragment'] ?? ''),
            'sub_product' => $subProduct
        ];

        return $this->productInfo;
    }

    /**
     * @return list<string>
     */
    private function getDownloadTypes(): array
    {
        $fragment = $this->getProductInfo()['fragment'] ?? '';
        $types = in_array($fragment, self::VALID_TYPES, true) === true ? [$fragment] : self::VALID_TYPES;

        return array_values(array_filter($types, fn(string $t): bool => $t !== 'manual'));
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

    /**
     * @return array<string, list<array<string, mixed>>>|null
     */
    private function fetchApiData(string $type): ?array
    {
        if (array_key_exists($type, $this->apiCache) === true) {
            return $this->apiCache[$type];
        }

        $info = $this->getProductInfo();
        if ($info === null) {
            $this->apiCache[$type] = null;
            return null;
        }

        $apiProduct = $info['sub_product'] !== '' ? $info['sub_product'] : $info['product'];
        $url = self::URI . 'api/v1/product/support/panel?product=' . urlencode($apiProduct) . '&type=' . urlencode($type);

        try {
            $data = Json::decode($this->fetchContents($url, self::HEADERS));
        } catch (\Exception) {
            $this->apiCache[$type] = null;
            return null;
        }

        if (is_array($data) === false || isset($data['result']['downloads']) === false) {
            $this->apiCache[$type] = null;
            return null;
        }

        $result = $data['result']['downloads'];
        $this->apiCache[$type] = $result;
        return $result;
    }

    private function decodeHtml(?string $str): string
    {
        if ($str === null || $str === '') {
            return '';
        }
        return html_entity_decode($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function cleanDescription(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/\s*(?:style|on\w+)\s*=\s*(["\']).*?\1/i', '', $text);
        $text = strip_tags($text, '<a><br><p>');
        $text = (string) preg_replace_callback('/<a\s+([^>]*?)>/is', $this->enhanceAnchorTag(...), $text);

        return nl2br($text);
    }

    /**
     * @param array<int, string> $m
     */
    private function enhanceAnchorTag(array $m): string
    {
        $attrs = $m[1];
        $lowerAttrs = strtolower($attrs);
        if (str_contains($lowerAttrs, 'target=') === false) {
            $attrs .= ' target="_blank"';
        }
        if (str_contains($lowerAttrs, 'rel=') === false) {
            $attrs .= ' rel="noopener noreferrer"';
        }
        if (str_contains($lowerAttrs, 'style=') === false) {
            $attrs .= ' style="' . self::CSS['link'] . '"';
        }
        return '<a ' . trim($attrs) . '>';
    }

    /**
     * @param array<string, mixed> $file
     * @param array{product: string, category: string, fragment: string, sub_product: string} $info
     * @return array<string, mixed>
     */
    private function buildFeedItem(array $file, string $subCategory, array $info, bool $hideAttachments): array
    {
        $rawTitle = $file['download_title'] ?? $subCategory;
        $title = $this->decodeHtml(is_scalar($rawTitle) === true ? (string) $rawTitle : $subCategory);

        $rawVersion = $file['download_version'] ?? '';
        $version = $this->decodeHtml(is_scalar($rawVersion) === true ? (string) $rawVersion : '');

        $itemTitle = "[{$subCategory}] {$title}";
        if ($version !== '') {
            $itemTitle .= " - {$version}";
        }

        $uri = $this->buildSupportUri($info);
        $content = $this->buildItemContent($file, $hideAttachments);

        $rawId = $file['download_id'] ?? null;
        $item = [
            'title'   => $itemTitle,
            'uri'     => $uri,
            'content' => $content,
            'uid'     => (is_scalar($rawId) === true && (string) $rawId !== '') ? (string) $rawId : $itemTitle
        ];

        if (isset($file['download_release']) === true && is_string($file['download_release']) === true && $file['download_release'] !== '') {
            $timestamp = strtotime($file['download_release']);
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }
        }

        return $item;
    }

    /**
     * @param array{product: string, category: string, fragment: string, sub_product: string} $info
     */
    private function buildSupportUri(array $info): string
    {
        $uri = self::URI . $info['category'] . '/' . $info['product'] . '/support';
        if ($info['sub_product'] !== '') {
            $uri .= '?sub_product=' . urlencode($info['sub_product']);
        }
        if ($info['fragment'] !== '') {
            $uri .= '#' . $info['fragment'];
        }
        return $uri;
    }

    /**
     * @param array<string, mixed> $file
     */
    private function buildItemContent(array $file, bool $hideAttachments): string
    {
        $content = '<div style="' . self::CSS['item'] . '">';

        if (isset($file['download_description']) === true && is_scalar($file['download_description']) === true) {
            $descStr = (string) $file['download_description'];
            if ($descStr !== '') {
                $desc = $this->cleanDescription($descStr);
                $content .= '<p style="' . self::CSS['p'] . '"><span style="' . self::CSS['label'] . '">Description:</span><br>' . $desc . '</p>';
            }
        }

        if (isset($file['os']) === true && is_scalar($file['os']) === true) {
            $osStr = (string) $file['os'];
            if ($osStr !== '') {
                $os = e($this->decodeHtml($osStr));
                $content .= '<p style="' . self::CSS['p'] . '"><span style="' . self::CSS['label'] . '">OS:</span> ' . $os . '</p>';
            }
        }

        if (isset($file['download_size']) === true && is_numeric($file['download_size']) === true) {
            $sizeMb = round((float) $file['download_size'] / (1024 * 1024), 2);
            $content .= '<p style="' . self::CSS['p'] . '"><span style="' . self::CSS['label'] . '">Size:</span> ' . $sizeMb . ' MB</p>';
        }

        if ($hideAttachments === false && isset($file['download_url']) === true && is_string($file['download_url']) === true && $file['download_url'] !== '') {
            $downloadUrl = e($file['download_url']);
            $content .= sprintf(
                '<p style="%s"><a href="%s" style="%s" target="_blank" rel="noopener noreferrer">Download</a></p>',
                self::CSS['p'],
                $downloadUrl,
                self::CSS['download']
            );
        }

        return $content . '</div>';
    }

    public function collectData(): void
    {
        $info = $this->getProductInfo();
        if ($info === null || $info['product'] === '' || $info['category'] === '') {
            throwClientException('Invalid URL format or could not extract product info. Expected format: https://www.msi.com/Category/Product-ID/support');
        }

        $hideAttachments = (bool) $this->getInput('hide_download_button');
        $allItems = [];
        $typesTried = [];

        foreach ($this->getDownloadTypes() as $type) {
            $typesTried[] = $type;
            $downloads = $this->fetchApiData($type);
            if ($downloads === null) {
                continue;
            }

            foreach ($downloads as $subCategory => $files) {
                if (strcasecmp((string) $subCategory, 'manual') === 0) {
                    continue;
                }

                if (is_array($files) === false || array_is_list($files) === false) {
                    continue;
                }

                foreach ($files as $file) {
                    if (is_array($file) === false) {
                        continue;
                    }

                    $hasUrl = isset($file['download_url']) === true && is_scalar($file['download_url']) === true && (string) $file['download_url'] !== '';
                    $hasTitle = isset($file['download_title']) === true && is_scalar($file['download_title']) === true && (string) $file['download_title'] !== '';

                    if ($hasUrl === false && $hasTitle === false) {
                        continue;
                    }

                    $allItems[] = $this->buildFeedItem($file, (string) $subCategory, $info, $hideAttachments);
                }
            }
        }

        if ($allItems === []) {
            throwServerException('No items found for types: ' . implode(', ', $typesTried) . '. Product: ' . $info['product'] . '. The MSI API may have changed or blocked the request.');
        }

        usort($allItems, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));

        foreach ($allItems as $item) {
            $this->items[] = $item;
        }
    }
}
