<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function urljoin;
use function video_embed_iframe;

final class WarhammerComBridge extends BridgeAbstract
{
    public const NAME = 'Warhammer Community Blog';
    public const URI = 'https://www.warhammer-community.com/';
    public const DESCRIPTION = 'Latest articles from the Warhammer Community blog';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        '' => [
            'limit' => [
                'name' => 'Item limit',
                'type' => 'number',
                'defaultValue' => 5,
                'title' => 'Maximum 20 articles',
            ],
        ],
    ];

    private const string LOCALE = 'en-gb';
    private const string SEARCH_PATH = 'api/search/news/';
    private const string ASSETS_URI = 'https://assets.warhammer-community.com/';
    private const int IMAGE_WIDTH = 1600;
    private const int LIMIT_MAX = 20;
    private const int ARTICLE_CACHE_TTL = 86400;
    private const int REF_DEPTH_MAX = 8;

    private const string JUNK_SELECTOR = 'script, style, link, meta, noscript, svg, button, form, input, select, textarea, .shared-cookieConsent';

    private const array KEEP_ATTRIBUTES = [
        'href', 'src', 'alt', 'title', 'target', 'colspan', 'rowspan', 'style', 'loading',
        'width', 'height', 'allow', 'allowfullscreen', 'frameborder', 'referrerpolicy',
    ];

    private const array IMAGE_DROP_ATTRIBUTES = ['width', 'height', 'srcset', 'sizes', 'align', 'hspace', 'vspace', 'border'];

    private const array CSS = [
        'img' => 'display:block; float:none; clear:both; width:auto; max-width: 1400px; height:auto; margin:12px 0;',
        'figure' => 'display:block; float:none; clear:both; width:auto; max-width: 1400px; margin:12px 0; text-align:left;',
        'caption' => 'display:block; float:none; clear:both; font-size:12px; color:#888; margin:4px 0; text-align:left;',
        'p' => 'margin:8px 0; text-align:left;',
        'ul' => 'display:block; float:none; clear:both; list-style-type:disc; margin:12px 0; padding-left:24px;',
        'ol' => 'display:block; float:none; clear:both; list-style-type:decimal; margin:12px 0; padding-left:24px;',
        'li' => 'display:list-item; margin:4px 0; text-align:left;',
        'table' => 'border-collapse:collapse; width:auto; max-width:100%; font-size:95%; margin:12px 0;',
        'cell' => 'border:1px solid #ddd; padding:6px 8px; vertical-align:top; text-align:left;',
        'heading' => 'margin:16px 0 8px 0; text-align:left;',
        'quote' => 'display:block; float:none; clear:both; border-left:4px solid #ccc; margin:12px 0; padding:4px 12px;',
        'video' => 'display:block; float:none; clear:both; max-width: 1400px; height:auto; margin:12px 0;',
        'hr' => 'margin:16px 0;',
        'bold' => 'font-weight:bold;',
    ];

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? 10);
        $limit = max(1, min(self::LIMIT_MAX, $limit));

        foreach ($this->fetchNews($limit) as $article) {
            $item = $this->buildItem($article);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwServerException('No articles found. The site may have changed its layout.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchNews(int $limit): array
    {
        $payload = Json::encode([
            'sortBy' => 'date_desc',
            'category' => '',
            'collections' => ['articles'],
            'game_systems' => [],
            'index' => 'news',
            'locale' => self::LOCALE,
            'page' => 0,
            'perPage' => $limit,
            'topics' => [],
        ], false);

        $response = getContents(
            self::URI . self::SEARCH_PATH,
            ['Content-Type' => 'application/json'],
            [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload]
        );

        $data = Json::decode($response);
        if (is_array($data) === false || isset($data['news']) === false || is_array($data['news']) === false) {
            throwServerException('Warhammer Community API returned an unexpected response');
        }

        $news = array_values(array_filter($data['news'], is_array(...)));

        /** @var list<array<string, mixed>> $news */
        return $news;
    }

    /**
     * @param array<string, mixed> $article
     * @return array<string, mixed>|null
     */
    private function buildItem(array $article): ?array
    {
        $path = trim(self::str($article['uri'] ?? null));
        $title = trim(self::str($article['title'] ?? null));
        if ($path === '' || $title === '') {
            return null;
        }

        $uri = self::URI . self::LOCALE . $path . '/';
        $uuid = trim(self::str($article['uuid'] ?? null));

        $content = $this->articleContent($uri, $uuid);
        if ($content === '') {
            $excerpt = trim(self::str($article['excerpt'] ?? null));
            $content = $excerpt !== '' ? '<p>' . e($excerpt) . '</p>' : '';
        }

        if ($content === '') {
            return null;
        }

        $item = [
            'title' => $title,
            'uri' => $uri,
            'content' => $content,
            'uid' => $uuid !== '' ? $uuid : $uri,
        ];

        $date = self::str($article['date_universal'] ?? null);
        if ($date === '') {
            $date = self::str($article['date'] ?? null);
        }

        $timestamp = $date !== '' ? strtotime($date) : false;
        if ($timestamp !== false) {
            $item['timestamp'] = $timestamp;
        }

        $categories = [];
        foreach (self::arr($article['topics'] ?? null) as $topic) {
            $name = trim(self::str(self::arr($topic)['title'] ?? null));
            if ($name !== '') {
                $categories[] = $name;
            }
        }

        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        return $item;
    }

    private function articleContent(string $uri, string $uuid): string
    {
        $cacheKey = 'article_' . md5($uri);
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        try {
            $html = getContents($uri);
        } catch (\HttpException $e) {
            $this->logger?->warning('Warhammer Community article fetch failed: ' . $e->getMessage());

            return '';
        }

        if ($html === '') {
            return '';
        }

        $raw = $this->structuredContent($html, $uuid);
        if ($raw === '') {
            $this->logger?->warning('Warhammer Community structured content unavailable, using rendered HTML: ' . $uri);
            $raw = $this->renderedContent($html);
        }

        if ($raw === '') {
            return '';
        }

        $content = $this->normalize($raw, $uri);
        if ($content !== '') {
            $this->saveCacheValue($cacheKey, $content, self::ARTICLE_CACHE_TTL);
        }

        return $content;
    }

    private function structuredContent(string $html, string $uuid): string
    {
        if ($uuid === '') {
            return '';
        }

        $blob = $this->flightData($html);
        $position = $blob !== '' ? strpos($blob, '"uuid":"' . $uuid . '"') : false;
        if ($position === false) {
            return '';
        }

        $start = strpos($blob, '"content":[', $position);
        if ($start === false) {
            return '';
        }

        $json = $this->jsonArray(substr($blob, $start + 10));
        if ($json === null) {
            return '';
        }

        try {
            $blocks = Json::decode($json);
        } catch (\JsonException $e) {
            $this->logger?->warning('Warhammer Community content blocks are not valid JSON: ' . $e->getMessage());

            return '';
        }

        if (is_array($blocks) === false) {
            return '';
        }

        return $this->renderBlocks(self::arr($this->resolveRefs($blocks, $blob, 0)));
    }

    private function flightData(string $html): string
    {
        if (preg_match_all('/self\.__next_f\.push\(\[1,("(?:[^"\\\\]|\\\\.)*")\]\)/', $html, $matches) === false) {
            return '';
        }

        $blob = '';
        foreach ($matches[1] as $literal) {
            try {
                $chunk = Json::decode($literal);
            } catch (\JsonException) {
                continue;
            }

            if (is_string($chunk) === true) {
                $blob .= $chunk;
            }
        }

        return $blob;
    }

    private function jsonArray(string $text): ?string
    {
        $depth = 0;
        $inString = false;
        $escape = false;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($inString === true) {
                if ($escape === true) {
                    $escape = false;
                } elseif ($char === '\\') {
                    $escape = true;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, 0, $i + 1);
                }
            }
        }

        return null;
    }

    private function resolveRefs(mixed $value, string $blob, int $depth): mixed
    {
        if ($depth >= self::REF_DEPTH_MAX) {
            return $value;
        }

        if (is_string($value) === true) {
            if (preg_match('/^\$([0-9a-f]+)$/', $value, $matches) === 1) {
                return $this->flightText($matches[1], $blob) ?? '';
            }

            return $value;
        }

        if (is_array($value) === false) {
            return $value;
        }

        $resolved = [];
        foreach ($value as $key => $item) {
            $resolved[$key] = $this->resolveRefs($item, $blob, $depth + 1);
        }

        return $resolved;
    }

    private function flightText(string $id, string $blob): ?string
    {
        $pattern = '/(?:^|\n)' . preg_quote($id, '/') . ':T([0-9a-f]+),/';
        if (preg_match($pattern, $blob, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $length = (int) hexdec($matches[1][0]);
        $offset = (int) $matches[0][1] + strlen($matches[0][0]);

        return $length > 0 ? substr($blob, $offset, $length) : null;
    }

    /**
     * @param array<array-key, mixed> $blocks
     */
    private function renderBlocks(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            if (is_array($block) === false) {
                continue;
            }

            $type = self::str($block['type'] ?? null);
            $content = $block['content'] ?? null;
            $data = self::arr($content);

            $parts[] = match ($type) {
                'text' => self::str($content),
                'iframe' => $this->video(self::str($data['iframe'] ?? null)),
                'image', 'full_width_image' => $this->figure($data['image'] ?? null, self::str($data['image_caption'] ?? null)) . self::str($data['text'] ?? null),
                'gallery', 'image_repeater' => $this->figures($data['images'] ?? null),
                'box_out', 'text_box_out' => $this->cards($data['cards'] ?? null),
                'banner_cta', 'article_banner_cta' => $this->banner($data),
                'buttons' => $this->buttons($data['buttons'] ?? null),
                'accordion_content' => $this->accordion($data['accordion'] ?? null),
                'recurring_text_block' => $this->renderBlocks($data),
                'anchor' => '',
                default => is_array($content) === true ? $this->renderBlocks($content) : self::str($content),
            };
        }

        return implode('', $parts);
    }

    private function figures(mixed $images): string
    {
        $html = '';
        foreach (self::arr($images) as $entry) {
            $data = self::arr($entry);
            $html .= $this->figure($data['image'] ?? null, self::str($data['image_caption'] ?? null));
        }

        return $html;
    }

    private function cards(mixed $cards): string
    {
        $html = '';
        foreach (self::arr($cards) as $entry) {
            $data = self::arr($entry);
            $html .= $this->figure($data['image'] ?? null, self::str($data['image_caption'] ?? null));
            $html .= self::str($data['content'] ?? null);
            $html .= $this->button($data['button'] ?? null);
        }

        return $html;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function banner(array $data): string
    {
        $html = $this->figure($data['image'] ?? null, self::str($data['caption'] ?? null));

        $text = trim(self::str($data['text'] ?? null));
        if ($text !== '') {
            $html .= '<p><strong>' . e($text) . '</strong></p>';
        }

        return $html . $this->button($data['button'] ?? null);
    }

    private function buttons(mixed $buttons): string
    {
        $html = '';
        foreach (self::arr($buttons) as $button) {
            $html .= $this->button($button);
        }

        return $html;
    }

    private function button(mixed $button): string
    {
        $data = self::arr($button);
        $url = trim(self::str($data['url'] ?? null));
        if ($url === '') {
            return '';
        }

        $text = trim(self::str($data['text'] ?? null));

        return '<p><a href="' . e($url) . '" rel="noopener">' . e($text !== '' ? $text : $url) . '</a></p>';
    }

    private function accordion(mixed $items): string
    {
        $html = '';
        foreach (self::arr($items) as $entry) {
            $data = self::arr($entry);
            $heading = trim(self::str($data['heading'] ?? null));
            if ($heading !== '') {
                $html .= '<h3>' . e($heading) . '</h3>';
            }

            $html .= $this->renderBlocks(self::arr($data['content'] ?? null));
        }

        return $html;
    }

    private function figure(mixed $image, string $caption): string
    {
        $data = self::arr($image);
        $src = $this->imageUrl(self::str($data['path'] ?? null));
        if ($src === '') {
            return '';
        }

        $html = '<figure><img src="' . e($src) . '" alt="' . e(self::str($data['alt'] ?? null)) . '">';
        if ($caption !== '') {
            $html .= '<figcaption>' . $caption . '</figcaption>';
        }

        return $html . '</figure>';
    }

    private function video(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $iframe = video_embed_iframe($url, ['width' => 1280, 'height' => 720, 'title' => 'Warhammer Community video']);

        return $iframe !== '' ? $iframe : '<p><a href="' . e($url) . '" rel="noopener">Watch video</a></p>';
    }

    private function imageUrl(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $separator = str_contains($path, '?') === true ? '&' : '?';

        if (str_starts_with($path, 'https://') === true || str_starts_with($path, 'http://') === true) {
            if (str_starts_with($path, self::ASSETS_URI) === true && str_starts_with($path, self::ASSETS_URI . 'img/') === false) {
                return self::ASSETS_URI . 'img/' . substr($path, strlen(self::ASSETS_URI)) . $separator . 'width=' . self::IMAGE_WIDTH;
            }

            return $path;
        }

        return self::ASSETS_URI . 'img/' . ltrim($path, '/') . $separator . 'width=' . self::IMAGE_WIDTH;
    }

    private function renderedContent(string $html): string
    {
        $content = parseHtmlDocument($html)->querySelector('.article-content');
        if ($content === null) {
            return '';
        }

        foreach ($content->querySelectorAll('button') as $button) {
            $document = $button->ownerDocument;
            $text = trim($button->textContent ?? '');
            if ($document === null || $text === '') {
                $button->remove();
                continue;
            }

            $heading = $document->createElement('h3');
            $heading->textContent = $text;
            $button->replaceWith($heading);
        }

        return $content->innerHTML;
    }

    private function normalize(string $html, string $base): string
    {
        $body = parseHtmlFragment($html)?->querySelector('body');
        if ($body === null) {
            return '';
        }

        foreach ($body->querySelectorAll(self::JUNK_SELECTOR) as $node) {
            $node->remove();
        }

        foreach ($body->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($base, $href));
            }

            $anchor->setAttribute('rel', 'noopener');
        }

        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '') {
                $src = trim($img->getAttribute('data-src') ?? '');
            }

            if ($src !== '') {
                $img->setAttribute('src', $this->imageUrl(urljoin($base, $src)));
            }

            foreach (self::IMAGE_DROP_ATTRIBUTES as $attribute) {
                $img->removeAttribute($attribute);
            }

            $img->setAttribute('loading', 'lazy');
        }

        $this->applyStyles($body);
        $this->stripAttributes($body);

        return break_annoying_html_tags($body->innerHTML, true);
    }

    private function applyStyles(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('*') as $node) {
            $align = '';
            $style = $node->getAttribute('style') ?? '';
            if (preg_match('/text-align\s*:\s*(left|center|right|justify)/i', $style, $matches) === 1) {
                $align = ' text-align:' . strtolower($matches[1]) . ';';
            }

            $class = $node->getAttribute('class') ?? '';
            $node->removeAttribute('style');

            $css = match ($node->localName) {
                'img' => self::CSS['img'],
                'figure', 'picture' => self::CSS['figure'],
                'figcaption' => self::CSS['caption'],
                'p' => self::CSS['p'],
                'ul' => self::CSS['ul'],
                'ol' => self::CSS['ol'],
                'li' => self::CSS['li'],
                'table' => self::CSS['table'],
                'td', 'th' => self::CSS['cell'],
                'h2', 'h3', 'h4', 'h5' => self::CSS['heading'],
                'blockquote' => self::CSS['quote'],
                'iframe' => self::CSS['video'],
                'hr' => self::CSS['hr'],
                'span' => str_contains($class, 'font-bold') === true ? self::CSS['bold'] : '',
                default => '',
            };

            if ($css !== '' || $align !== '') {
                $node->setAttribute('style', $css . $align);
            }
        }

        foreach ($body->querySelectorAll('table') as $table) {
            $row = $table->querySelector('tr');
            if ($row === null) {
                continue;
            }

            foreach ($row->querySelectorAll('td, th') as $cell) {
                $cell->setAttribute('style', self::CSS['cell'] . ' ' . self::CSS['bold']);
            }
        }
    }

    private function stripAttributes(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('*') as $node) {
            $remove = [];
            foreach ($node->attributes as $attribute) {
                if (in_array($attribute->name, self::KEEP_ATTRIBUTES, true) === false) {
                    $remove[] = $attribute->name;
                }
            }

            foreach ($remove as $name) {
                $node->removeAttribute($name);
            }
        }
    }

    private static function str(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }
}
