<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class WarThunderBridge extends BridgeAbstract
{
    public const NAME = 'War Thunder';
    public const URI = 'https://warthunder.com/';
    public const DESCRIPTION = 'Latest news from War Thunder official website with optional full article content';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const array CSS = [
        'img' => 'display: block; float: none; clear: both; max-width: 1400px; width: auto; height: auto; margin: 16px 0 16px 0; padding: 0;',
        'imglink' => 'display: block; float: none; clear: both;',
        'video' => 'display: block; float: none; clear: both; max-width: 1400px; width: 100%; height: auto; margin: 0; padding: 0;',
        'videobox' => 'display: block; float: none; clear: both; max-width: 1400px; margin: 16px 0; text-align: left;',
        'list' => 'display: block; float: none; clear: both; list-style-type: disc; margin: 16px 0 16px 24px; padding: 0; text-align: left;',
        'li' => 'display: list-item; margin: 4px 0; text-align: left;',
        'block' => 'display: block; float: none; clear: both; text-align: left;',
        'links' => 'display: block; float: none; clear: both; text-align: left; margin: 16px 0;',
    ];

    private const int LIMIT_PREVIEW_MAX = 10;
    private const int LIMIT_FULL_MAX = 5;
    private const int ITEMS_PER_PAGE = 18;
    private const int ARTICLE_CACHE_TTL = 86400;

    private const array DROP_TAGS = ['script', 'style', 'nav', 'footer'];
    private const array DROP_SELECTORS = ['.showcase', '.e-video__button'];
    private const array IMG_DROP_ATTRIBUTES = ['width', 'height', 'align', 'style', 'hspace', 'vspace', 'border'];
    private const array MEDIA_DROP_ATTRIBUTES = ['width', 'height', 'align', 'style'];

    private const array MONTHS = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        'января' => 1, 'февраля' => 2, 'марта' => 3, 'апреля' => 4, 'мая' => 5, 'июня' => 6,
        'июля' => 7, 'августа' => 8, 'сентября' => 9, 'октября' => 10, 'ноября' => 11, 'декабря' => 12,
        'janvier' => 1, 'février' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6,
        'juillet' => 7, 'août' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'décembre' => 12,
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
        'janeiro' => 1, 'fevereiro' => 2, 'março' => 3, 'maio' => 5, 'junho' => 6,
        'julho' => 7, 'setembro' => 9, 'outubro' => 10, 'novembro' => 11, 'dezembro' => 12,
        'stycznia' => 1, 'lutego' => 2, 'marca' => 3, 'kwietnia' => 4, 'maja' => 5, 'czerwca' => 6,
        'lipca' => 7, 'sierpnia' => 8, 'września' => 9, 'października' => 10, 'listopada' => 11, 'grudnia' => 12,
        'ledna' => 1, 'února' => 2, 'března' => 3, 'dubna' => 4, 'května' => 5, 'června' => 6,
        'července' => 7, 'srpna' => 8, 'září' => 9, 'října' => 10, 'listopadu' => 11, 'prosince' => 12,
    ];

    public const PARAMETERS = [
        '' => [
            'language' => [
                'name' => 'Language',
                'type' => 'list',
                'values' => [
                    'English' => 'en',
                    'Deutsch' => 'de',
                    'Русский' => 'ru',
                    'Français' => 'fr',
                    'Español' => 'es',
                    'Português' => 'pt',
                    'Polski' => 'pl',
                    'Čeština' => 'cz',
                    '한국어' => 'ko',
                    '中文' => 'zh',
                ],
                'defaultValue' => 'en',
            ],
            'fetch_full' => [
                'name' => 'Fetch full content',
                'type' => 'checkbox',
                'defaultValue' => false,
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => 10,
                'title' => 'Maximum: 10 for previews, 5 for full articles',
            ],
        ],
    ];

    public function collectData(): void
    {
        $language = (string) ($this->getInput('language') ?? 'en');
        $fetchFull = (bool) $this->getInput('fetch_full');
        $limit = $this->resolveLimit($fetchFull);

        $newsList = $this->fetchNewsList($language, $limit);

        if ($newsList === []) {
            throwServerException('Failed to fetch news from War Thunder.');
        }

        foreach ($newsList as $news) {
            $link = $news['link'];
            $content = $news['description'] !== '' ? '<p style="' . self::CSS['block'] . '">' . e($news['description']) . '</p>' : '';

            if ($news['image'] !== '') {
                $content = '<img src="' . e($news['image']) . '" style="' . self::CSS['img'] . '">' . $content;
            }

            if ($fetchFull === true && $link !== '') {
                $fullContent = $this->fetchFullContent($link);
                if ($fullContent !== '') {
                    $content = $fullContent;
                }
            }

            $this->items[] = [
                'title' => $news['title'],
                'uri' => $link,
                'content' => break_annoying_html_tags($content, true),
                'timestamp' => $news['date'],
                'uid' => $link,
            ];
        }
    }

    private function resolveLimit(bool $fetchFull): int
    {
        $maxLimit = $fetchFull === true ? self::LIMIT_FULL_MAX : self::LIMIT_PREVIEW_MAX;
        $limitInput = (int) ($this->getInput('limit') ?? $maxLimit);

        return $limitInput > 0 ? min($limitInput, $maxLimit) : $maxLimit;
    }

    /**
     * @return list<array{link: string, title: string, description: string, date: int, image: string}>
     */
    private function fetchNewsList(string $language, int $limit): array
    {
        $news = [];
        $pagesNeeded = (int) ceil($limit / self::ITEMS_PER_PAGE);

        for ($page = 1; $page <= $pagesNeeded; $page++) {
            $url = self::URI . $language . '/news' . ($page > 1 ? '?page=' . $page : '');
            $html = getContents($url);

            if ($html === '') {
                break;
            }

            $dom = parseHtmlDocument($html);

            foreach ($dom->querySelectorAll('.showcase__item.widget') as $item) {
                if (count($news) >= $limit) {
                    break 2;
                }

                $linkEl = $item->querySelector('.widget__link');
                $titleEl = $item->querySelector('.widget__title');

                if ($linkEl === null || $titleEl === null) {
                    continue;
                }

                $title = trim($titleEl->textContent ?? '');
                if ($title === '') {
                    continue;
                }

                $descEl = $item->querySelector('.widget__comment');
                $dateEl = $item->querySelector('.widget-meta__item--right');
                $imgEl = $item->querySelector('.widget__poster-media');

                $href = trim($linkEl->getAttribute('href') ?? '');
                $imageUrl = '';

                if ($imgEl !== null) {
                    $imageUrl = trim($imgEl->getAttribute('data-src') ?? '');
                    if ($imageUrl === '') {
                        $imageUrl = trim($imgEl->getAttribute('src') ?? '');
                    }
                }

                $news[] = [
                    'link' => $href !== '' ? urljoin(self::URI, $href) : '',
                    'title' => $title,
                    'description' => $descEl !== null ? trim($descEl->textContent ?? '') : '',
                    'date' => $this->parseDate($dateEl !== null ? trim($dateEl->textContent ?? '') : ''),
                    'image' => $imageUrl !== '' ? urljoin(self::URI, $imageUrl) : '',
                ];
            }
        }

        return $news;
    }

    private function parseDate(string $dateString): int
    {
        $dateString = trim($dateString);

        if ($dateString === '') {
            return time();
        }

        if (preg_match('/(\d{4})\s*[년年]\s*(\d{1,2})\s*[월月]\s*(\d{1,2})/u', $dateString, $matches) === 1) {
            return $this->makeTimestamp((int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        if (preg_match('/(\d{1,2})\.?\s+([\p{L}]+)\s+(\d{4})/u', $dateString, $matches) === 1) {
            $month = self::MONTHS[mb_strtolower($matches[2], 'UTF-8')] ?? null;
            if ($month !== null) {
                return $this->makeTimestamp((int) $matches[1], $month, (int) $matches[3]);
            }
        }

        $timestamp = strtotime($dateString);

        return $timestamp !== false && $timestamp !== 0 ? $timestamp : time();
    }

    private function makeTimestamp(int $day, int $month, int $year): int
    {
        if (checkdate($month, $day, $year) === false) {
            return time();
        }

        $timestamp = mktime(0, 0, 0, $month, $day, $year);

        return $timestamp !== false ? $timestamp : time();
    }

    private function fetchFullContent(string $link): string
    {
        $cacheKey = 'article_' . md5($link);
        $cached = $this->loadCacheValue($cacheKey);

        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        try {
            $html = getContents($link);
        } catch (\HttpException $e) {
            $this->logger?->warning('War Thunder article fetch failed: ' . $e->getMessage());
            return '';
        }

        if ($html === '') {
            return '';
        }

        $article = parseHtmlDocument($html)->querySelector('.section--narrow.article');

        if ($article === null) {
            return '';
        }

        $this->removeGarbage($article);
        $this->processImageContainers($article);
        $this->processScreenshotLinks($article);
        $this->styleContent($article);
        $this->styleVideoBlocks($article);

        $contentParts = [];
        foreach ($article->querySelectorAll('.g-col') as $col) {
            $contentParts[] = $col->innerHTML;
        }

        $content = implode("\n", $contentParts);

        if ($content !== '') {
            $this->saveCacheValue($cacheKey, $content, self::ARTICLE_CACHE_TTL);
        }

        return $content;
    }

    private function removeGarbage(\Dom\Element $article): void
    {
        $selector = implode(', ', array_merge(self::DROP_TAGS, self::DROP_SELECTORS));

        foreach ($article->querySelectorAll($selector) as $element) {
            $element->remove();
        }
    }

    private function processImageContainers(\Dom\Element $article): void
    {
        foreach ($article->querySelectorAll('.e-figure') as $figure) {
            $img = $figure->querySelector('img');
            if ($img === null) {
                continue;
            }

            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '') {
                $src = trim($img->getAttribute('data-src') ?? '');
            }

            $document = $figure->ownerDocument;
            if ($src === '' || $document === null) {
                continue;
            }

            $newImg = $document->createElement('img');
            $newImg->setAttribute('src', urljoin(self::URI, $src));
            $newImg->setAttribute('style', self::CSS['img']);

            $alt = trim($img->getAttribute('alt') ?? '');
            if ($alt !== '') {
                $newImg->setAttribute('alt', $alt);
            }

            $figure->replaceWith($newImg);
        }
    }

    private function processScreenshotLinks(\Dom\Element $article): void
    {
        foreach ($article->querySelectorAll('.e-screenshot__download-wrapper') as $wrapper) {
            $document = $wrapper->ownerDocument;
            $links = $wrapper->querySelectorAll('a.e-screenshot__download-link');

            if ($document === null || $links->length === 0) {
                $wrapper->remove();
                continue;
            }

            $paragraph = $document->createElement('p');
            $paragraph->setAttribute('style', self::CSS['links']);
            $added = 0;

            foreach ($links as $link) {
                $href = trim($link->getAttribute('href') ?? '');
                if ($href === '') {
                    continue;
                }

                if ($added > 0) {
                    $paragraph->append(' | ');
                }

                $anchor = $document->createElement('a');
                $anchor->setAttribute('href', urljoin(self::URI, $href));
                $anchor->setAttribute('target', '_blank');
                $anchor->setAttribute('rel', 'noopener');
                $anchor->textContent = trim($link->textContent ?? '');
                $paragraph->append($anchor);
                $added++;
            }

            if ($added === 0) {
                $wrapper->remove();
                continue;
            }

            $wrapper->replaceWith($paragraph);
        }
    }

    private function styleContent(\Dom\Element $article): void
    {
        foreach ($article->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '') {
                $src = trim($img->getAttribute('data-src') ?? '');
            }

            if ($src !== '') {
                $img->setAttribute('src', urljoin(self::URI, $src));
            }

            foreach (self::IMG_DROP_ATTRIBUTES as $attribute) {
                $img->removeAttribute($attribute);
            }

            $img->setAttribute('style', self::CSS['img']);
            $img->setAttribute('loading', 'lazy');
        }

        foreach ($article->querySelectorAll('ul') as $list) {
            $list->setAttribute('style', self::CSS['list']);
        }

        foreach ($article->querySelectorAll('li') as $item) {
            $item->setAttribute('style', self::CSS['li']);
        }

        foreach ($article->querySelectorAll('p, div, h1, h2, h3, h4, h5, h6') as $block) {
            $block->setAttribute('style', self::CSS['block']);
        }

        foreach ($article->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin(self::URI, $href));
            }

            $anchor->setAttribute('rel', 'noopener');

            if ($anchor->querySelector('img') !== null && trim($anchor->textContent ?? '') === '') {
                $anchor->setAttribute('style', self::CSS['imglink']);
            }
        }
    }

    private function styleVideoBlocks(\Dom\Element $article): void
    {
        foreach ($article->querySelectorAll('video') as $video) {
            $src = trim($video->getAttribute('src') ?? '');
            if ($src !== '') {
                $video->setAttribute('src', urljoin(self::URI, $src));
            }

            foreach (self::MEDIA_DROP_ATTRIBUTES as $attribute) {
                $video->removeAttribute($attribute);
            }

            $video->setAttribute('style', self::CSS['video']);
        }

        foreach ($article->querySelectorAll('.e-video') as $box) {
            $box->setAttribute('style', self::CSS['videobox']);

            foreach ($box->querySelectorAll('img, video') as $media) {
                $media->setAttribute('style', self::CSS['video']);
            }

            foreach ($box->querySelectorAll('a') as $anchor) {
                $anchor->setAttribute('style', self::CSS['imglink']);
            }
        }
    }
}
