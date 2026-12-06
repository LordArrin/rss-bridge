<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function break_annoying_html_tags;
use function e;
use function urljoin;
use function video_embed_provider;

final class ServerNewsBridge extends FeedExpander
{
    public const NAME = 'ServerNews';
    public const URI = 'https://servernews.ru/';
    public const DESCRIPTION = 'Latest ServerNews items by feed or a single digest of the previous day';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const string CONTEXT_LATEST = 'Latest items';
    private const string CONTEXT_DIGEST = 'Daily digest';

    private const int DEFAULT_LIMIT = 10;
    private const int LIMIT_MAX = 20;
    private const int DIGEST_CACHE_TIMEOUT = 43200;

    private const array FEEDS = [
        'reviews' => 'https://servernews.ru/rss',
        'news' => 'https://servernews.ru/news/rss',
    ];

    private const array FEED_LABELS = [
        'reviews' => 'ServerNews: Reviews',
        'news' => 'ServerNews: News',
    ];

    private const array CATEGORY_PARAMETER = [
        'name' => 'Category',
        'type' => 'list',
        'values' => [
            'Reviews' => 'reviews',
            'News' => 'news',
        ],
        'defaultValue' => 'reviews',
    ];

    private const array HIDE_IMAGES_PARAMETER = [
        'name' => 'Hide images',
        'type' => 'checkbox',
        'defaultValue' => true,
        'title' => 'Remove images embedded in feed content',
    ];

    private const array DROP_TAGS = ['script', 'style', 'object', 'embed', 'applet', 'svg', 'math', 'link', 'meta', 'base', 'form', 'input', 'button', 'textarea', 'select'];

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'item' => 'margin:0 0 16px 0;',
        'head' => 'margin:0 0 6px 0;',
        'time' => 'color:#888;',
        'text' => 'margin:0 0 8px 0;',
        'figure' => 'text-align:left; margin:8px 0;',
        'img' => 'display:block; float:none; max-width:1200px; width:auto; height:auto; margin:8px 0;',
        'imglink' => 'display:block;',
        'iframe' => 'max-width:100%;',
        'code' => 'white-space:pre-wrap; overflow-wrap:break-word; word-break:break-word; margin:8px 0; padding:8px; font-family:monospace; font-size:13px;',
        'list' => 'padding-left:24px; margin:8px 0; list-style-position:outside;',
        'li' => 'display:list-item; list-style-type:inherit; margin:4px 0;',
    ];

    private const string COLOR_STYLE_PATTERN = '/(?<![-\w])(?:color|background|background-color)\s*:[^;"\']*(?:;|$)/i';

    private const string HASHTAG_PATTERN = '/#([^\s#<]+)/u';
    private const string ICON_SELECTOR = 'img[src*="/external/icons/"]';

    public const PARAMETERS = [
        self::CONTEXT_LATEST => [
            'category' => self::CATEGORY_PARAMETER,
            'limit' => [
                'name' => 'Item limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum 20 items',
            ],
            'hide_images' => self::HIDE_IMAGES_PARAMETER,
        ],
        self::CONTEXT_DIGEST => [
            'category' => self::CATEGORY_PARAMETER,
            'hide_images' => self::HIDE_IMAGES_PARAMETER,
        ],
    ];

    private int $dayStart = 0;
    private int $dayEnd = 0;

    public function getName(): string
    {
        return self::FEED_LABELS[$this->category()] ?? parent::getName();
    }

    public function getCacheTimeout(): int
    {
        return $this->isDigest() === true ? self::DIGEST_CACHE_TIMEOUT : self::CACHE_TIMEOUT;
    }

    public function collectData(): void
    {
        $category = $this->category();
        $digest = $this->isDigest();

        if ($digest === true) {
            $timezone = new \DateTimeZone(date_default_timezone_get());
            $todayStart = (new \DateTimeImmutable('now', $timezone))->setTime(0, 0);
            $this->dayStart = $todayStart->modify('-1 day')->getTimestamp();
            $this->dayEnd = $todayStart->getTimestamp();
        }

        $this->collectExpandableDatas(self::FEEDS[$category], $digest === true ? -1 : $this->itemLimit());

        $entries = $this->collectEntries($digest);
        if ($entries === []) {
            $this->items = [];

            return;
        }

        if ($digest === true) {
            $this->items = [$this->buildDigest($entries, $category)];

            return;
        }

        $items = [];
        foreach ($entries as $entry) {
            $items[] = $this->buildItem($entry);
        }

        $this->items = $items;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|false
     */
    protected function parseItem(array $item): array|false
    {
        if ($this->isDigest() === false) {
            return $item;
        }

        $timestamp = $item['timestamp'] ?? null;
        if (is_int($timestamp) === false || $timestamp < $this->dayStart || $timestamp >= $this->dayEnd) {
            return false;
        }

        return $item;
    }

    private function isDigest(): bool
    {
        return $this->queriedContext === self::CONTEXT_DIGEST;
    }

    private function hideImages(): bool
    {
        return (bool) $this->getInput('hide_images');
    }

    private function category(): string
    {
        $category = (string) $this->getInput('category');

        return isset(self::FEEDS[$category]) === true ? $category : 'reviews';
    }

    private function itemLimit(): int
    {
        $requested = (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT);

        return min($requested > 0 ? $requested : self::DEFAULT_LIMIT, self::LIMIT_MAX);
    }

    /**
     * @return list<array{ts: int|null, title: string, uri: string, content: string, enclosure: string, tags: list<string>}>
     */
    private function collectEntries(bool $ascending): array
    {
        $entries = [];

        foreach ($this->items as $item) {
            $title = $item['title'] ?? null;
            $uri = $item['uri'] ?? null;
            $content = $item['content'] ?? null;
            if (is_string($title) === false || is_string($uri) === false || is_string($content) === false) {
                continue;
            }

            $title = trim($title);
            $uri = trim($uri);
            if ($title === '' || $uri === '') {
                continue;
            }

            $timestamp = $item['timestamp'] ?? null;
            $enclosures = $item['enclosures'] ?? null;
            $enclosure = is_array($enclosures) === true && isset($enclosures[0]) === true && is_string($enclosures[0]) === true ? $enclosures[0] : '';

            $tags = [];
            if (preg_match_all(self::HASHTAG_PATTERN, $content, $matches) !== false) {
                foreach ($matches[1] as $tag) {
                    if (in_array($tag, $tags, true) === false) {
                        $tags[] = $tag;
                    }
                }
            }

            $entries[] = [
                'ts' => is_int($timestamp) === true ? $timestamp : null,
                'title' => $title,
                'uri' => $uri,
                'content' => trim($content),
                'enclosure' => $enclosure,
                'tags' => $tags,
            ];
        }

        $direction = $ascending === true ? 1 : -1;
        usort($entries, static fn(array $a, array $b): int => $direction * (($a['ts'] ?? 0) <=> ($b['ts'] ?? 0)));

        return $entries;
    }

    /**
     * @param array{ts: int|null, title: string, uri: string, content: string, enclosure: string, tags: list<string>} $entry
     * @return array<string, mixed>
     */
    private function buildItem(array $entry): array
    {
        $item = [
            'title' => $entry['title'],
            'uri' => $entry['uri'],
            'content' => sprintf('<div style="%s">%s</div>', self::CSS['wrapper'], $this->entryBody($entry)),
            'uid' => hash('sha256', $entry['uri']),
        ];

        if ($entry['ts'] !== null) {
            $item['timestamp'] = $entry['ts'];
        }

        if ($entry['tags'] !== []) {
            $item['categories'] = $entry['tags'];
        }

        return $item;
    }

    /**
     * @param list<array{ts: int|null, title: string, uri: string, content: string, enclosure: string, tags: list<string>}> $entries
     * @return array<string, mixed>
     */
    private function buildDigest(array $entries, string $category): array
    {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $day = (new \DateTimeImmutable('@' . $this->dayStart))->setTimezone($timezone);

        $content = sprintf('<div style="%s">', self::CSS['wrapper']);
        foreach ($entries as $entry) {
            $time = $entry['ts'] !== null ? (new \DateTimeImmutable('@' . $entry['ts']))->setTimezone($timezone)->format('H:i') : '';

            $content .= sprintf('<div style="%s">', self::CSS['item']);
            $content .= sprintf(
                '<p style="%s"><span style="%s">%s</span> <a href="%s" rel="noopener"><b>%s</b></a></p>',
                self::CSS['head'],
                self::CSS['time'],
                e($time),
                e($entry['uri']),
                e($entry['title'])
            );
            $content .= $this->entryBody($entry);
            $content .= '</div>';
        }

        return [
            'title' => self::FEED_LABELS[$category] . ' за ' . $day->format('d.m.Y'),
            'uri' => $this->getURI(),
            'content' => $content . '</div>',
            'timestamp' => $entries[count($entries) - 1]['ts'] ?? $this->dayStart,
            'uid' => 'servernews-' . $category . '-' . $day->format('Y-m-d'),
        ];
    }

    /**
     * @param array{ts: int|null, title: string, uri: string, content: string, enclosure: string, tags: list<string>} $entry
     */
    private function entryBody(array $entry): string
    {
        $raw = $entry['content'];
        $body = $this->fragmentBody($raw);

        if ($body === null || $body->firstElementChild === null) {
            $body = $this->fragmentBody(sprintf('<p style="%s">%s</p>', self::CSS['text'], nl2br(e($raw), false)));
        }

        if ($body === null) {
            return '';
        }

        $this->stripHashtags($body);
        $this->trimTail($body);
        $this->removeIconImages($body);

        if ($this->hideImages() === true) {
            $this->removeImages($body);
        } else {
            $this->prependEnclosure($body, $entry['enclosure']);
        }

        $this->dropJunk($body);
        $this->unwrapLegacyTags($body);
        $this->stripColors($body);
        $this->styleCodeAndLists($body);
        $this->handleIframes($body);
        $this->styleImages($body);
        $this->styleLinks($body);

        return break_annoying_html_tags($body->innerHTML, true);
    }

    private function fragmentBody(string $html): ?\Dom\Element
    {
        $fragment = parseHtmlFragment($html);

        return $fragment !== null ? $fragment->querySelector('body') : null;
    }

    private function stripHashtags(\Dom\Element $body): void
    {
        foreach ($this->textNodes($body) as $node) {
            $text = $node->textContent ?? '';
            $cleaned = preg_replace(self::HASHTAG_PATTERN, '', $text);

            if (is_string($cleaned) === true && $cleaned !== $text) {
                $node->textContent = rtrim($cleaned);
            }
        }
    }

    /**
     * @return list<\Dom\Text>
     */
    private function textNodes(\Dom\Element $root): array
    {
        $nodes = [];

        foreach ($root->childNodes as $child) {
            if ($child instanceof \Dom\Text === true) {
                $nodes[] = $child;
            } elseif ($child instanceof \Dom\Element === true) {
                foreach ($this->textNodes($child) as $nested) {
                    $nodes[] = $nested;
                }
            }
        }

        return $nodes;
    }

    private function trimTail(\Dom\Element $body): void
    {
        $node = $body->lastChild;

        while ($node !== null) {
            if ($node instanceof \Dom\Text === true && trim($node->textContent ?? '') === '') {
                $previous = $node->previousSibling;
                $node->remove();
                $node = $previous;
                continue;
            }

            if ($node instanceof \Dom\Element === true && $node->localName === 'br') {
                $previous = $node->previousSibling;
                $node->remove();
                $node = $previous;
                continue;
            }

            break;
        }
    }

    private function removeIconImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll(self::ICON_SELECTOR) as $img) {
            $img->remove();
        }
    }

    private function prependEnclosure(\Dom\Element $body, string $enclosure): void
    {
        $document = $body->ownerDocument;
        if ($enclosure === '' || $document === null || $body->querySelector('img') !== null) {
            return;
        }

        $img = $document->createElement('img');
        $img->setAttribute('src', $this->cleanImageUrl($enclosure));
        $body->prepend($img);
    }

    private function removeImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img, picture') as $node) {
            $parent = $node->parentElement;
            $node->remove();

            if ($parent !== null && $parent->localName === 'a' && $parent->firstElementChild === null && trim($parent->textContent ?? '') === '') {
                $parent->remove();
            }
        }

        foreach ($body->querySelectorAll('video[poster]') as $video) {
            $video->removeAttribute('poster');
        }
    }

    private function dropJunk(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll(implode(', ', self::DROP_TAGS)) as $node) {
            $node->remove();
        }
    }

    private function unwrapLegacyTags(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('font, center') as $node) {
            if ($node->isConnected === false) {
                continue;
            }

            $children = [];
            foreach ($node->childNodes as $child) {
                $children[] = $child;
            }

            $document = $node->ownerDocument;
            if ($node->localName !== 'center' || $document === null) {
                $node->replaceWith(...$children);
                continue;
            }

            $block = $document->createElement('div');
            $block->setAttribute('style', self::CSS['figure']);
            $block->append(...$children);
            $node->replaceWith($block);
        }
    }

    private function stripColors(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('[color], [bgcolor], [xmlns]') as $node) {
            $node->removeAttribute('color');
            $node->removeAttribute('bgcolor');
            $node->removeAttribute('xmlns');
        }

        foreach ($body->querySelectorAll('[style]') as $node) {
            $style = $node->getAttribute('style') ?? '';
            $style = trim(trim(preg_replace(self::COLOR_STYLE_PATTERN, '', $style) ?? $style), ';');

            if ($style === '') {
                $node->removeAttribute('style');
            } else {
                $node->setAttribute('style', $style);
            }
        }
    }

    private function styleCodeAndLists(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('pre') as $pre) {
            $pre->setAttribute('style', self::CSS['code']);
        }

        foreach ($body->querySelectorAll('ul, ol') as $list) {
            $list->setAttribute('style', 'list-style-type:' . $this->listMarker($list, $body) . '; ' . self::CSS['list']);
        }

        foreach ($body->querySelectorAll('li') as $li) {
            $li->setAttribute('style', self::CSS['li']);
        }
    }

    private function listMarker(\Dom\Element $list, \Dom\Element $root): string
    {
        if ($list->localName === 'ol') {
            return 'decimal';
        }

        $depth = 0;
        $parent = $list->parentElement;
        while ($parent !== null && $parent->isSameNode($root) === false) {
            if ($parent->localName === 'ul' || $parent->localName === 'ol') {
                $depth++;
            }

            $parent = $parent->parentElement;
        }

        return match ($depth) {
            0 => 'disc',
            1 => 'circle',
            default => 'square',
        };
    }

    private function handleIframes(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('iframe') as $iframe) {
            $src = trim($iframe->getAttribute('src') ?? '');
            if ($src !== '' && video_embed_provider($src) !== null) {
                $iframe->setAttribute('style', $this->mergeStyle($iframe->getAttribute('style'), self::CSS['iframe']));
                $iframe->setAttribute('loading', 'lazy');
                continue;
            }

            $document = $iframe->ownerDocument;
            if ($src === '' || $document === null) {
                $iframe->remove();
                continue;
            }

            $link = $document->createElement('a');
            $link->setAttribute('href', $src);
            $link->setAttribute('rel', 'noopener');
            $link->textContent = 'Watch video';
            $iframe->replaceWith($link);
        }
    }

    private function styleImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '') {
                $img->setAttribute('src', $this->cleanImageUrl($src));
            }

            $img->setAttribute('style', $this->mergeStyle($img->getAttribute('style'), self::CSS['img']));
            $img->setAttribute('loading', 'lazy');

            foreach (['align', 'hspace', 'vspace', 'width', 'height', 'border'] as $attribute) {
                $img->removeAttribute($attribute);
            }

            $parent = $img->parentElement;
            if ($parent !== null && $parent->localName === 'a' && trim($parent->textContent ?? '') === '') {
                $parent->setAttribute('style', self::CSS['imglink']);
            }
        }
    }

    private function styleLinks(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href !== '') {
                $link->setAttribute('href', urljoin(self::URI, $href));
            }

            $link->setAttribute('rel', 'noopener');
        }
    }

    private function cleanImageUrl(string $url): string
    {
        $url = trim(ltrim(trim($url), '|'));
        if ($url === '') {
            return '';
        }

        $url = urljoin(self::URI, $url);
        $url = preg_replace('/\?.*$/', '', $url) ?? $url;
        $url = preg_replace('#/sm\.#', '/', $url) ?? $url;

        return preg_replace('/\.(800|400|200|100)\./', '.', $url) ?? $url;
    }

    private function mergeStyle(?string $existing, string $extra): string
    {
        $existing = trim($existing ?? '');

        return $existing === '' ? $extra : rtrim($existing, ';') . '; ' . $extra;
    }
}
