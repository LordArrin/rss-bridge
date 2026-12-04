<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function strip_invisible_unicode;
use function urljoin;

final class PepperRuBridge extends BridgeAbstract
{
    public const NAME = 'Pepper.ru';
    public const URI = 'https://www.pepper.ru';
    public const DESCRIPTION = 'Returns deals from Pepper.ru by feed, group or keyword';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    private const int DEFAULT_LIMIT = 20;
    private const int MAX_LIMIT = 100;
    private const int MAX_PAGES = 10;
    private const string CARD_SELECTOR = 'article.deal-card';
    private const string TITLE_SELECTOR = '.custom-card-title a';
    private const string PRICE_BOX_SELECTOR = '.custom-card-title + div';
    private const string IMAGE_SELECTOR = 'img[id^="image-"]';
    private const string AUTHOR_SELECTOR = 'img.rounded-full';
    private const string TEMPERATURE_SELECTOR = '[class*="hotness_value_"]';
    private const string COUPON_SELECTOR = '.coupon-code-copy';
    private const string NEXT_SELECTOR = 'a[rel="next"]';
    private const string IMAGE_STYLE = 'max-width:100%; height:auto; display:block; margin:8px 0';

    public const PARAMETERS = [
        'Feed' => [
            'feed' => [
                'name' => 'Feed',
                'type' => 'list',
                'values' => [
                    'Hot' => 'hot',
                    'New' => 'new',
                    'Discussed' => 'discussed',
                ],
                'defaultValue' => 'new',
            ],
        ],
        'Group' => [
            'group' => [
                'name' => 'Group',
                'type' => 'text',
                'exampleValue' => 'external-ssd',
                'title' => 'Group slug from the URL: the part after https://www.pepper.ru/groups/',
                'required' => true,
            ],
        ],
        'Search' => [
            'q' => [
                'name' => 'Keyword',
                'type' => 'text',
                'exampleValue' => 'ssd',
                'required' => true,
            ],
        ],
        'global' => [
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of deals to return (max 100)',
            ],
            'hide_expired' => [
                'name' => 'Hide expired deals',
                'type' => 'checkbox',
                'defaultValue' => false,
            ],
        ],
    ];

    public function getIcon(): string
    {
        return self::URI . '/favicon.ico';
    }

    public function getURI(): string
    {
        return match ($this->queriedContext) {
            'Group' => self::URI . '/groups/' . rawurlencode(trim((string) $this->getInput('group'))),
            'Search' => self::URI . '/selective_search?' . http_build_query(['keyword' => trim((string) $this->getInput('q')), 'search_list' => 'deals', 'sort_type' => 'new']),
            default => self::URI . '/' . $this->feedSlug(),
        };
    }

    public function getName(): string
    {
        $suffix = match ($this->queriedContext) {
            'Group' => 'Group ' . trim((string) $this->getInput('group')),
            'Search' => 'Search ' . trim((string) $this->getInput('q')),
            default => $this->getKey('feed') ?? 'New',
        };

        return self::NAME . ' - ' . $suffix;
    }

    public function collectData(): void
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT)));
        $hideExpired = (bool) $this->getInput('hide_expired');
        $seen = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $dom = getSimpleHTMLDOM($this->pageUrl($page));
            $cards = $dom->querySelectorAll(self::CARD_SELECTOR);
            if (count($cards) === 0) {
                break;
            }

            foreach ($cards as $card) {
                $id = trim($card->getAttribute('data-gtm-deal-id') ?? '');
                if ($id === '' || isset($seen[$id]) === true) {
                    continue;
                }
                $seen[$id] = true;

                if ($hideExpired === true && str_contains($card->textContent ?? '', 'Истекло') === true) {
                    continue;
                }

                $item = $this->buildItem($card, $id);
                if ($item !== null) {
                    $this->items[] = $item;
                }

                if (count($this->items) >= $limit) {
                    break 2;
                }
            }

            if ($dom->querySelector(self::NEXT_SELECTOR) === null) {
                break;
            }
        }

        if ($this->items === []) {
            throwServerException('No deals found. Check the group slug or keyword, or the page layout may have changed.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildItem(\Dom\Element $card, string $id): ?array
    {
        $link = $card->querySelector(self::TITLE_SELECTOR);
        $title = $link !== null ? strip_invisible_unicode(trim($link->textContent ?? '')) : '';
        if ($title === '') {
            return null;
        }

        $href = trim($link?->getAttribute('href') ?? '');
        $permalink = trim($card->getAttribute('data-permalink') ?? '');
        $path = $href !== '' ? $href : $permalink;
        $uri = $path !== '' ? urljoin(self::URI . '/', $path) : self::URI . '/deals/' . $id;

        $temperature = $this->temperature($card);
        $item = [
            'title' => $temperature !== '' ? $temperature . ' ' . $title : $title,
            'uri' => $uri,
            'uid' => 'pepper-ru-' . $id,
            'content' => $this->content($card, $uri, $title),
        ];

        $author = $this->author($card);
        if ($author !== '') {
            $item['author'] = $author;
        }

        $store = trim($card->getAttribute('data-gtm-store') ?? '');
        if ($store !== '') {
            $item['categories'] = [$store];
        }

        $timestamp = $this->timestamp($card);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }

    private function content(\Dom\Element $card, string $uri, string $title): string
    {
        $store = trim($card->getAttribute('data-gtm-store') ?? '');
        $priceBox = $card->querySelector(self::PRICE_BOX_SELECTOR);
        $price = $priceBox !== null ? trim($priceBox->querySelector('.font-bold')->textContent ?? '') : '';
        $old = $priceBox !== null ? trim($priceBox->querySelector('.line-through')->textContent ?? '') : '';
        $discount = '';
        if ($priceBox !== null && preg_match('/\((\d+\s*%)\)/u', $priceBox->textContent ?? '', $m) === 1) {
            $discount = trim($m[1]);
        }

        $line = '';
        if ($store !== '') {
            $line .= '<strong>' . e($store) . '</strong>';
        }
        if ($price !== '') {
            $line .= ($line !== '' ? ' &mdash; ' : '') . '<strong>' . e($price) . '</strong>';
        }
        if ($old !== '') {
            $line .= ' <span style="text-decoration:line-through;">' . e($old) . '</span>';
        }
        if ($discount !== '') {
            $line .= ' (' . e($discount) . ')';
        }

        $content = $line !== '' ? '<p>' . $line . '</p>' : '';

        $description = $this->description($card);
        if ($description !== '') {
            $content .= '<p>' . e($description) . '</p>';
        }

        $coupon = $this->coupon($card);
        if ($coupon !== '') {
            $content .= '<p><strong>Промокод:</strong> <code>' . e($coupon) . '</code></p>';
        }

        $image = $this->image($card);
        if ($image !== '') {
            $content .= '<p><a href="' . e($uri) . '"><img src="' . e($image) . '" alt="' . e($title) . '" style="' . self::IMAGE_STYLE . '"></a></p>';
        }

        return $content !== '' ? $content : e($title);
    }

    private function description(\Dom\Element $card): string
    {
        $node = $card->querySelector('p');
        if ($node === null) {
            return '';
        }

        $text = strip_invisible_unicode(trim($node->textContent ?? ''));
        $cleaned = preg_replace('/\s*Показать ещё\s*$/u', '', $text);

        return trim(is_string($cleaned) === true ? $cleaned : $text);
    }

    private function coupon(\Dom\Element $card): string
    {
        $icon = $card->querySelector(self::COUPON_SELECTOR);
        $parent = $icon?->parentElement;
        if ($parent === null) {
            return '';
        }

        return strip_invisible_unicode(trim($parent->querySelector('span')->textContent ?? ''));
    }

    private function image(\Dom\Element $card): string
    {
        $img = $card->querySelector(self::IMAGE_SELECTOR);
        if ($img === null) {
            return '';
        }

        $src = trim($img->getAttribute('src') ?? '');
        if ($src === '' || str_starts_with($src, 'data:') === true) {
            $src = trim($img->getAttribute('data-src') ?? '');
        }

        return $src !== '' ? urljoin(self::URI . '/', $src) : '';
    }

    private function author(\Dom\Element $card): string
    {
        $img = $card->querySelector(self::AUTHOR_SELECTOR);

        return $img !== null ? strip_invisible_unicode(trim($img->getAttribute('alt') ?? '')) : '';
    }

    private function temperature(\Dom\Element $card): string
    {
        $node = $card->querySelector(self::TEMPERATURE_SELECTOR);
        if ($node === null) {
            return '';
        }

        $text = preg_replace('/\s+/u', '', $node->textContent ?? '');

        return preg_match('/-?\d+/u', is_string($text) === true ? $text : '', $m) === 1 ? $m[0] . '°' : '';
    }

    private function timestamp(\Dom\Element $card): ?int
    {
        $node = $card->querySelector('span.text-xs');
        $text = $node !== null ? trim($node->textContent ?? '') : '';

        return $this->relativeTimestamp($text);
    }

    private function relativeTimestamp(string $text): ?int
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        if ($text === '') {
            return null;
        }

        if (str_contains($text, 'меньше минуты') === true) {
            return time();
        }

        if (str_contains($text, 'вчера') === true) {
            return time() - 86400;
        }

        if (preg_match('/(\d+)\s*(минут|час|день|дня|дней|недел|месяц|год|года|лет)/u', $text, $m) !== 1) {
            return null;
        }

        $seconds = match ($m[2]) {
            'минут' => 60,
            'час' => 3600,
            'день', 'дня', 'дней' => 86400,
            'недел' => 604800,
            'месяц' => 2592000,
            default => 31536000,
        };

        return time() - ((int) $m[1]) * $seconds;
    }

    private function feedSlug(): string
    {
        $feed = (string) $this->getInput('feed');

        return in_array($feed, ['hot', 'new', 'discussed'], true) === true ? $feed : 'new';
    }

    private function pageUrl(int $page): string
    {
        $base = $this->getURI();
        if ($page <= 1) {
            return $base;
        }

        $separator = str_contains($base, '?') === true ? '&' : '?';

        return $base . $separator . 'page=' . $page;
    }
}
