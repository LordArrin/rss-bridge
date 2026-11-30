<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function break_annoying_html_tags;
use function e;
use function urljoin;
use function video_embed_provider;

final class IxbtGamesBridge extends FeedExpander
{
    public const NAME = 'iXBT.games';
    public const URI = 'https://ixbt.games/';
    public const DESCRIPTION = 'Latest iXBT.games news or articles';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    private const int DEFAULT_LIMIT = 10;
    private const int LIMIT_MAX = 20;

    private const array FEEDS = [
        'news' => 'https://ixbt.games/export/news/rss.xml',
        'articles' => 'https://ixbt.games/export/articles/rss.xml',
    ];

    private const array FEED_LABELS = [
        'news' => 'iXBT.games: News',
        'articles' => 'iXBT.games: Articles',
    ];

    private const array FEED_PARAMETER = [
        'name' => 'Feed',
        'type' => 'list',
        'values' => [
            'News' => 'news',
            'Articles' => 'articles',
        ],
        'defaultValue' => 'news',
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
        'text' => 'margin:0 0 8px 0;',
        'figure' => 'text-align:left; margin:8px 0;',
        'figcaption' => 'font-size:12px; color:#888; margin:4px 0;',
        'img' => 'display:block; float:none; max-width:1200px; width:auto; height:auto; margin:8px 0;',
        'imglink' => 'display:block;',
        'iframe' => 'max-width:100%;',
        'code' => 'white-space:pre-wrap; overflow-wrap:break-word; word-break:break-word; margin:8px 0; padding:8px; font-family:monospace; font-size:13px;',
        'list' => 'padding-left:24px; margin:8px 0; list-style-position:outside;',
        'li' => 'display:list-item; list-style-type:inherit; margin:4px 0;',
    ];

    private const string COLOR_STYLE_PATTERN = '/(?<![-\w])(?:color|background|background-color)\s*:[^;"\']*(?:;|$)/i';

    public const PARAMETERS = [
        '' => [
            'feed' => self::FEED_PARAMETER,
            'limit' => [
                'name' => 'Item limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum 20 items',
            ],
            'hide_images' => self::HIDE_IMAGES_PARAMETER,
        ],
    ];

    public function getName(): string
    {
        return self::FEED_LABELS[$this->feed()] ?? parent::getName();
    }

    public function collectData(): void
    {
        $this->collectExpandableDatas(self::FEEDS[$this->feed()], $this->itemLimit());

        $entries = $this->collectEntries();
        if ($entries === []) {
            $this->items = [];

            return;
        }

        $items = [];
        foreach ($entries as $entry) {
            $items[] = $this->buildItem($entry);
        }

        $this->items = $items;
    }

    private function feed(): string
    {
        $feed = (string) $this->getInput('feed');

        return isset(self::FEEDS[$feed]) === true ? $feed : 'news';
    }

    private function hideImages(): bool
    {
        return (bool) $this->getInput('hide_images');
    }

    private function itemLimit(): int
    {
        $requested = (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT);

        return min($requested > 0 ? $requested : self::DEFAULT_LIMIT, self::LIMIT_MAX);
    }

    /**
     * @return list<array{ts: int|null, title: string, uri: string, content: string, enclosure: string, author: string}>
     */
    private function collectEntries(): array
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
            $author = $item['author'] ?? null;

            $entries[] = [
                'ts' => is_int($timestamp) === true ? $timestamp : null,
                'title' => $title,
                'uri' => $uri,
                'content' => trim($content),
                'enclosure' => $enclosure,
                'author' => is_string($author) === true ? trim($author) : '',
            ];
        }

        usort($entries, static fn(array $a, array $b): int => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));

        return $entries;
    }

    /**
     * @param array{ts: int|null, title: string, uri: string, content: string, enclosure: string, author: string} $entry
     * @return array<string, mixed>
     */
    private function buildItem(array $entry): array
    {
        $item = [
            'title' => $entry['title'],
            'uri' => $entry['uri'],
            'content' => sprintf('<div style="%s">%s</div>', self::CSS['wrapper'], $this->entryBody($entry)),
            'uid' => $entry['uri'],
        ];

        if ($entry['ts'] !== null) {
            $item['timestamp'] = $entry['ts'];
        }

        if ($entry['author'] !== '') {
            $item['author'] = $entry['author'];
        }

        return $item;
    }

    /**
     * @param array{ts: int|null, title: string, uri: string, content: string, enclosure: string, author: string} $entry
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

        if ($this->hideImages() === true) {
            $this->removeImages($body);
        } else {
            $this->prependEnclosure($body, $entry['enclosure']);
        }

        $this->dropJunk($body);
        $this->removeReadMoreSection($body);
        $this->unwrapLegacyTags($body);
        $this->stripColors($body);
        $this->styleCodeAndLists($body);
        $this->handleIframes($body);
        $this->styleFigures($body);
        $this->styleImages($body);
        $this->styleLinks($body);

        return break_annoying_html_tags($body->innerHTML, true);
    }

    private function fragmentBody(string $html): ?\Dom\Element
    {
        $fragment = parseHtmlFragment($html);

        return $fragment !== null ? $fragment->querySelector('body') : null;
    }

    private function prependEnclosure(\Dom\Element $body, string $enclosure): void
    {
        $document = $body->ownerDocument;
        if ($enclosure === '' || $document === null || $body->querySelector('img') !== null) {
            return;
        }

        $img = $document->createElement('img');
        $img->setAttribute('src', urljoin(self::URI, $enclosure));
        $body->prepend($img);
    }

    private function removeImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('figure') as $figure) {
            if ($figure->querySelector('img, picture') !== null) {
                $figure->remove();
            }
        }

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

    private function removeReadMoreSection(\Dom\Element $body): void
    {
        // Ищем заголовки или абзацы, содержащие триггерную фразу
        $candidates = $body->querySelectorAll('h2, h3, h4, p, strong, b');
        foreach ($candidates as $el) {
            $text = mb_strtolower($el->textContent ?? '', 'UTF-8');
            if (mb_strpos($text, 'читайте ещё материалы по теме') !== false || mb_strpos($text, 'читайте также') !== false) {
                $parent = $el->parentElement;
                if ($parent !== null) {
                    $current = $el;
                    // Удаляем сам элемент с фразой и все последующие соседние элементы до конца родителя
                    while ($current !== null) {
                        $next = $current->nextElementSibling;
                        $current->remove();
                        $current = $next;
                    }
                }
                // Прерываем после первого совпадения, так как блок всегда в конце
                break;
            }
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

    private function styleFigures(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('figure') as $figure) {
            $figure->setAttribute('style', $this->mergeStyle($figure->getAttribute('style'), self::CSS['figure']));
        }

        foreach ($body->querySelectorAll('figcaption') as $caption) {
            $caption->setAttribute('style', $this->mergeStyle($caption->getAttribute('style'), self::CSS['figcaption']));
        }
    }

    private function styleImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '') {
                $img->setAttribute('src', urljoin(self::URI, $src));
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

    private function mergeStyle(?string $existing, string $extra): string
    {
        $existing = trim($existing ?? '');

        return $existing === '' ? $extra : rtrim($existing, ';') . '; ' . $extra;
    }
}
