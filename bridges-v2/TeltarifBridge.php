<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function e;
use function strip_invisible_unicode;

final class TeltarifBridge extends FeedExpander
{
    public const NAME = 'Teltarif.de News';
    public const URI = 'https://www.teltarif.de';
    public const DESCRIPTION = 'Returns all news with full text without ads';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int ARTICLE_CACHE_TTL = 43200;
    private const string APCU_KEY_PREFIX = 'TeltarifBridge_';

    public const PARAMETERS = [
        '' => [
            'category' => [
                'name' => 'Category',
                'type' => 'list',
                'values' => [
                    'Alle News' => 'https://www.teltarif.de/feed/news/20.rss2',
                    'Festnetz-News' => 'https://www.teltarif.de/feed/news/festnetz/20.rss2',
                    'Internet News' => 'https://www.teltarif.de/feed/news/internet/20.rss2',
                    'Mobilfunk News' => 'https://www.teltarif.de/feed/news/mobilfunk/20.rss2',
                    'Handy & Co. News' => 'https://www.teltarif.de/feed/news/handy/20.rss2',
                    'Broadcast News' => 'https://www.teltarif.de/feed/news/r/20.rss2',
                    'Mobile Computing News' => 'https://www.teltarif.de/feed/news/mobilecomputing/20.rss2',
                ],
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Specify number of full articles to return',
                'defaultValue' => 5,
            ],
        ],
    ];

    private int $maxItems = 5;

    public function collectData(): void
    {
        $this->maxItems = (int) ($this->getInput('limit') ?? 5);
        $this->collectExpandableDatas((string) $this->getInput('category'), 20);
    }

    protected function parseItem(array $item): array|false
    {
        $title = (string) ($item['title'] ?? '');
        if (count($this->items) >= $this->maxItems || str_starts_with($title, 'ANZEIGE') === true) {
            return false;
        }

        $uri = str_replace('https://www.teltarif.de/nr0/', 'https://www.teltarif.de/', (string) ($item['uri'] ?? ''));
        $item['uri'] = $uri;
        $item['uid'] = $uri;

        try {
            $dom = $this->fetchArticleDom($uri);
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                $this->logger->warning('Teltarif article fetch failed for ' . $uri . ': ' . $e->getMessage());
            }
            return $item;
        }
        if ($dom === null) {
            return $item;
        }

        if (
            $dom->querySelector('#ttAffiDisc') !== null
            || $dom->querySelector('#LxTaglist a[href="/tag/schnaeppchen/"]') !== null
        ) {
            return false;
        }

        $address = $dom->querySelector('address');
        if ($address !== null) {
            $item['author'] = trim(preg_replace('/^Von\s+/i', '', $address->textContent ?? '') ?? '');
        }

        $content = '';

        $abstract = $dom->querySelector('div.abstract');
        if ($abstract !== null) {
            $content .= $abstract->innerHTML . "<br>\n<br>\n";
        }

        $enclosures = $item['enclosures'] ?? [];
        $thumbnail = is_array($enclosures) === true ? ($enclosures[0] ?? null) : null;
        if (is_string($thumbnail) === true && $thumbnail !== '') {
            $content .= '<img src="' . e($thumbnail) . '"><br>';
            $item['thumbnail'] = $thumbnail;
        }

        $art = $dom->querySelector('div.art');
        if ($art !== null) {
            $removeSelector = 'script, style, noscript, aside, table, [class*="ttAffiBoxWrapper"], [class*="bf-banner"], [class*="noprint"], [class*="ttCopyAni"], [role="figure"]';
            foreach ($art->querySelectorAll($removeSelector) as $adNode) {
                $adNode->remove();
            }

            foreach ($art->querySelectorAll('a[class*="ttAffiLink"], a[class*="affiliate-link"], a[rel*="sponsored"]') as $affiLink) {
                $affiLink->replaceWith($affiLink->textContent ?? '');
            }

            $inlineTags = ['a', 'span', 'b', 'strong', 'i', 'em', 'u', 'br', 'sub', 'sup', 'code'];
            $currentP = null;
            foreach (iterator_to_array($art->childNodes) as $node) {
                if ($node instanceof \Dom\Element && in_array($node->localName, $inlineTags, true) === false) {
                    $currentP = null;
                    continue;
                }
                if ($node instanceof \Dom\Text === false && $node instanceof \Dom\Element === false) {
                    $currentP = null;
                    continue;
                }
                if ($currentP === null) {
                    if ($node instanceof \Dom\Text && trim($node->textContent ?? '') === '') {
                        continue;
                    }
                    $currentP = $dom->createElement('p');
                    $node->before($currentP);
                }
                $currentP->append($node);
            }

            $blocks = $art->querySelectorAll('p, h2, h3, blockquote');
            $lastBlock = $blocks->length > 0 ? $blocks->item($blocks->length - 1) : null;
            foreach ($blocks as $child) {
                $tag = $child->localName;
                $plain = trim($child->textContent ?? '');

                if (
                    $child->querySelector('a[href^="/blackfriday/"], a[href^="/tarifcheck/"]') !== null
                    || preg_match('/^(Auch interessant|Mehr zum Thema|Lesen Sie auch)\s*:/iu', $plain) === 1
                ) {
                    continue;
                }

                if (
                    $lastBlock !== null
                    && $child->isSameNode($lastBlock) === true
                    && $tag === 'p'
                    && $child->hasAttribute('class') === false
                    && $child->querySelector('a[href*="/news/"]') !== null
                ) {
                    continue;
                }

                $inner = trim($child->innerHTML);
                if ($inner !== '') {
                    $content .= '<' . $tag . '>' . $inner . '</' . $tag . ">\n";
                }
            }
        }

        if ($content !== '') {
            $item['content'] = strip_invisible_unicode($content);
        }

        $item['enclosures'] = [];

        return $item;
    }

    private function fetchArticleDom(string $uri): ?\Dom\HTMLDocument
    {
        $cacheKey = self::APCU_KEY_PREFIX . md5($uri);
        $html = apcu_fetch($cacheKey, $success);
        if ($success === false || is_string($html) === false || $html === '') {
            $html = getContents($uri);
            if ($html === '') {
                return null;
            }
            if (mb_check_encoding($html, 'UTF-8') === false) {
                $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
            }
            apcu_store($cacheKey, $html, self::ARTICLE_CACHE_TTL);
        }
        return parseHtmlDocument($html, 'UTF-8');
    }
}
