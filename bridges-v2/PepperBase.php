<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function strip_invisible_unicode;
use function urljoin;

abstract class PepperBase extends BridgeAbstract
{
    public const CACHE_TIMEOUT = 3600;

    protected const array LANG = [];
    protected const array SELECTORS = [];
    protected const int PROXY_TIMEOUT_MS = 120000;

    private const int TITLE_CACHE_TTL = 1296000;
    private const string IMAGE_TRANSFORM = '/re/202x202/qt/70/';
    private const int MIN_DUPLICATE_LENGTH = 3;

    private string $feedTitle = '';

    public function collectData(): void
    {
        match ($this->queriedContext) {
            $this->lang('context-keyword') => $this->collectDeals($this->searchUri()),
            $this->lang('context-group') => $this->collectGroup(),
            $this->lang('context-talk') => $this->collectTalk(),
            default => throwClientException('Unknown context.'),
        };
    }

    public function getURI(): string
    {
        return match ($this->queriedContext) {
            $this->lang('context-keyword') => $this->searchUri(),
            $this->lang('context-group') => $this->groupUri(),
            $this->lang('context-talk') => $this->talkUri(),
            default => parent::getURI(),
        };
    }

    public function getName(): string
    {
        if ($this->queriedContext === $this->lang('context-keyword')) {
            return static::NAME . ' - ' . $this->lang('title-keyword') . ': ' . trim((string) $this->getInput('q'));
        }

        if ($this->queriedContext === $this->lang('context-group')) {
            $group = trim((string) $this->getInput('group'));
            $title = $this->feedTitle !== '' ? $this->feedTitle : $group;
            $order = $this->getKey('order');

            return static::NAME . ' - ' . $this->lang('title-group') . ': ' . $title . ($order !== null ? ' - ' . $order : '');
        }

        if ($this->queriedContext === $this->lang('context-talk')) {
            $title = $this->feedTitle !== '' ? $this->feedTitle : $this->talkUri();

            return static::NAME . ' - ' . $this->lang('title-talk') . ': ' . $title;
        }

        return parent::getName();
    }

    protected function lang(string $key): string
    {
        $value = static::LANG[$key] ?? '';

        return is_string($value) === true ? $value : '';
    }

    protected function selector(string $key): string
    {
        $value = static::SELECTORS[$key] ?? '';

        return is_string($value) === true ? $value : '';
    }

    protected function getProxyProfile(): string
    {
        return '';
    }

    protected function fetchHtml(string $url): string
    {
        $profile = $this->getProxyProfile();
        if ($profile === '') {
            return getContents($url);
        }

        return getProtectedContents($url, $profile, [
            'timeout' => static::PROXY_TIMEOUT_MS,
            'cache_ttl' => static::CACHE_TIMEOUT,
        ]);
    }

    private function collectGroup(): void
    {
        $url = $this->groupUri();
        $html = $this->fetchHtml($url);
        $this->feedTitle = $this->resolveGroupTitle($html);
        $this->parseDeals($html);
    }

    private function collectDeals(string $url): void
    {
        $this->parseDeals($this->fetchHtml($url));
    }

    private function parseDeals(string $html): void
    {
        $cards = $this->selector('cards');
        if ($cards === '') {
            throwServerException('This bridge does not define a deal card selector.');
        }

        $dom = parseHtmlDocument($html);
        $articles = $dom->querySelectorAll($cards);

        if (count($articles) === 0) {
            $noResults = $this->selector('no-results');
            if ($noResults !== '' && $dom->querySelector($noResults) !== null) {
                throwClientException('No deals found for the given criteria.');
            }

            throwServerException('No deal articles found. The page layout may have changed or the request was blocked.');
        }

        foreach ($articles as $article) {
            $thread = $this->threadData($article);
            $item = $thread !== null ? $this->dealItem($thread, $article) : $this->cardItem($article);

            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwServerException('Deal articles were found but no data could be extracted. The page layout may have changed.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function threadData(\Dom\Element $article): ?array
    {
        $selector = $this->selector('vue-payload');
        if ($selector === '') {
            return null;
        }

        foreach ($article->querySelectorAll($selector) as $node) {
            $raw = trim($node->getAttribute('data-vue3') ?? '');
            if ($raw === '') {
                continue;
            }

            try {
                $data = Json::decode($raw);
            } catch (\JsonException) {
                continue;
            }

            if (is_array($data) === false) {
                continue;
            }

            $props = $data['props'] ?? null;
            $thread = is_array($props) === true ? ($props['thread'] ?? null) : null;

            if (is_array($thread) === true && isset($thread['threadId']) === true) {
                return $thread;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $thread
     * @return array<string, mixed>|null
     */
    private function dealItem(array $thread, \Dom\Element $article): ?array
    {
        $id = $this->scalar($thread['threadId'] ?? null);
        $slug = $this->scalar($thread['titleSlug'] ?? null);
        $title = strip_invisible_unicode($this->scalar($thread['title'] ?? null));

        if ($id === '' || $title === '') {
            return null;
        }

        $uri = $this->lang('bridge-uri') . $this->lang('uri-deal') . ($slug !== '' ? $slug . '-' : '') . $id;

        $blocks = [
            $this->priceBlock($thread),
            $this->discountBlock($thread),
            $this->shippingBlock($thread),
            $this->merchantBlock($thread),
            $this->localBlock($thread),
        ];

        $rendered = [$title];
        $body = '';
        foreach ($blocks as $block) {
            $body .= $block['html'];
            if ($block['text'] !== '') {
                $rendered[] = $block['text'];
            }
        }

        $body .= $this->descriptionBlock($article, $rendered);

        $image = $this->imageBlock($thread, $uri, $title);
        $content = $this->renderTable($image, $body);
        $title = $this->titleWithTemperature($title, $this->scalar($thread['temperature'] ?? null));

        $item = [
            'uri' => $uri,
            'uid' => $this->lang('bridge-name') . '-' . $id,
            'title' => $title,
            'content' => $content !== '' ? $content : e($title),
        ];

        $author = $this->nested($thread, ['user', 'username']);
        if ($author !== '') {
            $item['author'] = $author;
        }

        $published = $thread['publishedAt'] ?? null;
        if (is_int($published) === true && $published > 0) {
            $item['timestamp'] = $published;
        } elseif (is_string($published) === true && is_numeric($published) === true) {
            $item['timestamp'] = (int) $published;
        }

        return $item;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cardItem(\Dom\Element $article): ?array
    {
        $selector = $this->selector('deal-link');
        $link = $selector !== '' ? $article->querySelector($selector) : null;
        if ($link === null) {
            return null;
        }

        $href = trim($link->getAttribute('href') ?? '');
        $title = strip_invisible_unicode(trim($link->textContent ?? ''));
        if ($href === '' || $title === '') {
            return null;
        }

        $uri = urljoin($this->lang('bridge-uri'), $href);
        $body = $this->descriptionBlock($article, [$title]);
        $image = $this->cardImage($article, $uri, $title);
        $content = $this->renderTable($image, $body);
        $title = $this->titleWithTemperature($title, $this->cardTemperature($article));

        $item = [
            'uri' => $uri,
            'title' => $title,
            'content' => $content !== '' ? $content : e($title),
        ];

        if (preg_match('#-(\d+)$#', $uri, $matches) === 1) {
            $item['uid'] = $this->lang('bridge-name') . '-' . $matches[1];
        }

        return $item;
    }

    private function titleWithTemperature(string $title, string $temperature): string
    {
        return $temperature !== '' ? $temperature . '° ' . $title : $title;
    }

    private function cardImage(\Dom\Element $article, string $uri, string $title): string
    {
        $primary = $this->selector('card-image');
        $fallback = $this->selector('card-image-fallback');

        $img = $primary !== '' ? $article->querySelector($primary) : null;
        if ($img === null && $fallback !== '') {
            $img = $article->querySelector($fallback);
        }
        if ($img === null) {
            return '';
        }

        $src = trim($img->getAttribute('src') ?? '');
        if ($src === '') {
            return '';
        }

        return '<a href="' . e($uri) . '"><img src="' . e($src) . '" alt="' . e($title) . '" /></a>';
    }

    private function cardTemperature(\Dom\Element $article): string
    {
        $selector = $this->selector('card-temperature');
        $node = $selector !== '' ? $article->querySelector($selector) : null;
        if ($node === null) {
            return '';
        }

        $text = trim($node->textContent ?? '');

        return preg_match('/-?\d+/', $text, $matches) === 1 ? $matches[0] : '';
    }

    private function renderTable(string $image, string $body): string
    {
        if ($image === '' && $body === '') {
            return '';
        }

        return '<table><tr><td>' . $image . '</td><td>' . $body . '</td></tr></table>';
    }

    /**
     * @param list<string> $rendered
     */
    private function descriptionBlock(\Dom\Element $article, array $rendered): string
    {
        $selector = $this->selector('description');
        if ($selector === '') {
            return '';
        }

        $best = null;
        $bestLength = 0;

        foreach ($article->querySelectorAll($selector) as $candidate) {
            $length = $this->residualLength($candidate, $rendered);
            if ($length > $bestLength) {
                $best = $candidate;
                $bestLength = $length;
            }
        }

        if ($best === null) {
            return '';
        }

        $this->stripRendered($best, $rendered);

        return break_annoying_html_tags($best->innerHTML);
    }

    /**
     * @param list<string> $rendered
     */
    private function residualLength(\Dom\Element $element, array $rendered): int
    {
        if ($this->isDealLink($element) === true) {
            return 0;
        }

        $text = $this->compact($element->textContent ?? '');
        if (mb_strlen($text, 'UTF-8') >= self::MIN_DUPLICATE_LENGTH && $this->isRendered($text, $rendered) === true) {
            return 0;
        }

        $length = 0;
        foreach ($element->childNodes as $child) {
            if ($child instanceof \Dom\Element === true) {
                $length += $this->residualLength($child, $rendered);
            } elseif ($child instanceof \Dom\Text === true) {
                $length += mb_strlen($this->compact($child->textContent ?? ''), 'UTF-8');
            }
        }

        return $length;
    }

    private function isDealLink(\Dom\Element $element): bool
    {
        if ($element->localName !== 'a') {
            return false;
        }

        $href = $element->getAttribute('href') ?? '';
        $path = '/' . $this->lang('uri-deal');

        return $href !== '' && str_contains($href, $path) === true;
    }

    /**
     * @param list<string> $rendered
     */
    private function stripRendered(\Dom\Element $node, array $rendered): void
    {
        $selector = $this->selector('description-inner');
        if ($selector === '') {
            return;
        }

        $elements = [];
        foreach ($node->querySelectorAll($selector) as $element) {
            $elements[] = $element;
        }

        foreach (array_reverse($elements) as $element) {
            if ($element->parentElement === null) {
                continue;
            }

            if ($this->isDealLink($element) === true) {
                $element->remove();
                continue;
            }

            $text = $this->compact($element->textContent ?? '');
            if (mb_strlen($text, 'UTF-8') < self::MIN_DUPLICATE_LENGTH) {
                continue;
            }

            if ($this->isRendered($text, $rendered) === true) {
                $element->remove();
            }
        }
    }

    /**
     * @param list<string> $rendered
     */
    private function isRendered(string $text, array $rendered): bool
    {
        foreach ($rendered as $line) {
            $compact = $this->compact($line);
            if ($compact !== '' && str_contains($compact, $text) === true) {
                return true;
            }
        }

        return false;
    }

    private function compact(string $text): string
    {
        $cleaned = preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', '', $text);
        $cleaned = is_string($cleaned) === true ? $cleaned : $text;

        return mb_strtolower(str_replace(',', '.', $cleaned), 'UTF-8');
    }

    /**
     * @param array<string, mixed> $thread
     */
    private function imageBlock(array $thread, string $uri, string $title): string
    {
        $image = $thread['mainImage'] ?? null;
        $src = '';

        if (is_array($image) === true) {
            $path = $this->scalar($image['path'] ?? null);
            $name = $this->scalar($image['name'] ?? null);
            $uid = $this->scalar($image['uid'] ?? null);
            if ($path !== '' && $name !== '' && $uid !== '') {
                $src = $this->lang('image-host') . $path . '/' . $name . self::IMAGE_TRANSFORM . $uid;
            }
        }

        if ($src === '') {
            $src = $this->scalar($thread['threadImageUrl'] ?? null);
        }

        if ($src === '') {
            return '';
        }

        return '<a href="' . e($uri) . '"><img src="' . e($src) . '" alt="' . e($title) . '" /></a>';
    }

    /**
     * @param array<string, mixed> $thread
     * @return array{html: string, text: string}
     */
    private function priceBlock(array $thread): array
    {
        $discountType = $thread['discountType'] ?? null;
        if ($discountType !== null && $discountType !== '') {
            return ['html' => '', 'text' => ''];
        }

        $price = $this->scalar($thread['price'] ?? null);
        if ($price === '') {
            return ['html' => '', 'text' => ''];
        }

        $text = $this->lang('price') . ': ' . $price . ' ' . $this->lang('currency');

        return ['html' => '<div>' . e($text) . '</div>', 'text' => $text];
    }

    /**
     * @param array<string, mixed> $thread
     * @return array{html: string, text: string}
     */
    private function discountBlock(array $thread): array
    {
        $old = $this->number($thread['nextBestPrice'] ?? null);
        $new = $this->number($thread['price'] ?? null);
        if ($old <= 0.0) {
            return ['html' => '', 'text' => ''];
        }

        $percentage = $this->number($thread['percentage'] ?? null);
        if ($percentage === 0.0 && $new > 0.0) {
            $percentage = round(100 - ($new * 100 / $old), 2);
        }

        $oldText = $this->formatNumber($old) . ' ' . $this->lang('currency');
        $newText = '-' . $this->formatNumber($percentage) . ' %';
        $text = $this->lang('discount') . ': ' . $oldText . ' ' . $newText;

        $html = '<div>' . e($this->lang('discount')) . ': <span style="text-decoration: line-through;">'
            . e($oldText) . '</span> ' . e($newText) . '</div>';

        return ['html' => $html, 'text' => $text];
    }

    /**
     * @param array<string, mixed> $thread
     * @return array{html: string, text: string}
     */
    private function shippingBlock(array $thread): array
    {
        $shipping = $thread['shipping'] ?? null;
        if (is_array($shipping) === false || isset($shipping['isFree']) === false) {
            return ['html' => '', 'text' => ''];
        }

        $text = $this->lang('shipping') . ': ' . $this->scalar($shipping['price'] ?? null) . ' ' . $this->lang('currency');

        return ['html' => '<div>' . e($text) . '</div>', 'text' => $text];
    }

    /**
     * @param array<string, mixed> $thread
     * @return array{html: string, text: string}
     */
    private function merchantBlock(array $thread): array
    {
        $merchant = $thread['merchant'] ?? null;
        if (is_array($merchant) === false) {
            return ['html' => '', 'text' => ''];
        }

        $id = $this->scalar($merchant['merchantId'] ?? null);
        $name = $this->scalar($merchant['merchantName'] ?? null);
        if ($id === '' || $name === '') {
            return ['html' => '', 'text' => ''];
        }

        $uri = $this->lang('bridge-uri') . $this->lang('uri-merchant') . $id;
        $text = $this->lang('origin') . ': ' . $name;
        $html = '<div>' . e($this->lang('origin')) . ': <a href="' . e($uri) . '">' . e($name) . '</a></div>';

        return ['html' => $html, 'text' => $text];
    }

    /**
     * @param array<string, mixed> $thread
     * @return array{html: string, text: string}
     */
    private function localBlock(array $thread): array
    {
        if (($thread['isLocal'] ?? false) !== true) {
            return ['html' => '', 'text' => ''];
        }

        $text = $this->lang('deal-type') . ': ' . $this->lang('localdeal');

        return ['html' => '<div>' . e($text) . '</div>', 'text' => $text];
    }

    private function collectTalk(): void
    {
        $threadUrl = $this->talkUri();
        if (preg_match('/-(\d{1,20})$/', $threadUrl, $matches) !== 1) {
            throwClientException($this->lang('thread-error'));
        }

        $this->feedTitle = $this->resolveTalkTitle($threadUrl);

        $endpoint = $this->lang('bridge-uri') . 'graphql';
        $payload = Json::encode([
            'query' => $this->commentsQuery(),
            'variables' => [
                'filter' => [
                    'threadId' => ['eq' => $matches[1]],
                    'order' => ['direction' => 'Descending'],
                ],
                'page' => 1,
            ],
        ], false);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/plain, */*',
            'X-Pepper-Txn: threads.show',
            'X-Request-Type: application/vnd.pepper.v1+json',
            'X-Requested-With: XMLHttpRequest',
        ];

        $cookies = $this->sessionCookies($endpoint);
        if ($cookies !== '') {
            $headers[] = 'Cookie: ' . $cookies;
        }

        $body = getContents($endpoint, $headers, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
        ]);

        try {
            $data = Json::decode($body);
        } catch (\JsonException $e) {
            throwServerException('Invalid GraphQL response: ' . $e->getMessage());
        }

        $comments = is_array($data) === true ? ($data['data']['comments']['items'] ?? null) : null;
        if (is_array($comments) === false) {
            throwServerException('GraphQL returned no comments. The thread may be private or the API has changed.');
        }

        $onlyWithUrl = (bool) $this->getInput('only_with_url');

        foreach ($comments as $comment) {
            if (is_array($comment) === false) {
                continue;
            }

            $content = $this->scalar($comment['preparedHtmlContent'] ?? null);
            if ($content === '') {
                continue;
            }

            if ($onlyWithUrl === true && $this->hasExternalLink($content) === false) {
                continue;
            }

            $author = $this->nested($comment, ['user', 'username']);
            $created = $this->scalar($comment['createdAt'] ?? null);
            $url = $this->scalar($comment['url'] ?? null);
            $id = $this->scalar($comment['commentId'] ?? null);

            $item = [
                'uri' => $url !== '' ? $url : $threadUrl,
                'title' => ($author !== '' ? $author : 'Anonymous') . ($created !== '' ? ' - ' . $created : ''),
                'content' => break_annoying_html_tags($content),
            ];

            if ($id !== '') {
                $item['uid'] = $this->lang('bridge-name') . '-comment-' . $id;
            }
            if ($author !== '') {
                $item['author'] = $author;
            }

            $timestamp = $created !== '' ? strtotime($created) : false;
            if ($timestamp !== false && $timestamp > 0) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }
    }

    private function hasExternalLink(string $html): bool
    {
        $linkSelector = $this->selector('comment-link');
        if ($linkSelector === '') {
            return false;
        }

        $body = parseHtmlFragment($html)?->querySelector('body');
        if ($body === null) {
            return false;
        }

        $links = count($body->querySelectorAll($linkSelector));
        $quoteSelector = $this->selector('comment-quote-link');
        $quotes = $quoteSelector !== '' ? count($body->querySelectorAll($quoteSelector)) : 0;

        return $links > 0 && $links > $quotes;
    }

    private function sessionCookies(string $url): string
    {
        try {
            $response = getContents($url, [], [], true);
        } catch (\Throwable $e) {
            $this->logger?->info('pepper: could not obtain session cookies: ' . $e->getMessage());

            return '';
        }

        $headers = $response->getHeader('set-cookie', true);
        if (is_array($headers) === false) {
            return '';
        }

        $cookies = [];
        foreach ($headers as $header) {
            $pair = trim(explode(';', $header)[0]);
            if ($pair !== '' && in_array($pair, $cookies, true) === false) {
                $cookies[] = $pair;
            }
        }

        return implode('; ', $cookies);
    }

    private function commentsQuery(): string
    {
        return <<<'GRAPHQL'
query comments($filter:CommentFilter!,$limit:Int,$page:Int){comments(filter:$filter,limit:$limit,page:$page){
items{...commentFields}pagination{...paginationFields}}}fragment commentFields on Comment{commentId threadId url
preparedHtmlContent user{...userMediumAvatarFields...userNameFields...userPersonaFields bestBadge{...badgeFields}}
reactionCounts{type count}deletable currentUserReaction{type}reported reportable source status createdAt updatedAt
ignored popular deletedBy{username}notes{content createdAt user{username}}lastEdit{reason timeAgo userId}}fragment
userMediumAvatarFields on User{userId isDeletedOrPendingDeletion imageUrls(slot:"default",variations:
["user_small_avatar"])}fragment userNameFields on User{userId username isUserProfileHidden isDeletedOrPendingDeletion}
fragment userPersonaFields on User{persona{type text}}fragment badgeFields on Badge{badgeId level{...badgeLevelFields}}
fragment badgeLevelFields on BadgeLevel{key name description}fragment paginationFields on Pagination{count current last
next previous size order}
GRAPHQL;
    }

    private function resolveGroupTitle(string $html): string
    {
        $group = trim((string) $this->getInput('group'));
        $cacheKey = 'group_title_' . md5($group);
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        $title = '';
        $pattern = '/threadGroupName":"([^"]*)","threadGroupUrlName":"' . preg_quote($group, '/') . '"/';
        if (preg_match($pattern, $html, $matches) === 1) {
            $title = trim($matches[1]);
        }

        if ($title === '') {
            $selector = $this->selector('group-heading');
            $heading = $selector !== '' ? parseHtmlDocument($html)->querySelector($selector) : null;
            $text = $heading !== null ? trim($heading->textContent ?? '') : '';
            $trim = $this->lang('group-heading-trim');
            $cleaned = $trim !== '' ? preg_replace($trim, '', $text) : $text;
            $title = trim(is_string($cleaned) === true ? $cleaned : $text);
        }

        if ($title === '') {
            $title = $group;
        }

        $this->saveCacheValue($cacheKey, $title, self::TITLE_CACHE_TTL);

        return $title;
    }

    private function resolveTalkTitle(string $url): string
    {
        $cacheKey = 'talk_title_' . md5($url);
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        $title = '';
        $selector = $this->selector('page-title');

        try {
            if ($selector !== '') {
                $node = parseHtmlDocument($this->fetchHtml($url))->querySelector($selector);
                $title = $node !== null ? trim($node->textContent ?? '') : '';
            }
        } catch (\Throwable $e) {
            $this->logger?->info('pepper: could not fetch thread title: ' . $e->getMessage());
        }

        if ($title === '') {
            return '';
        }

        $this->saveCacheValue($cacheKey, $title, self::TITLE_CACHE_TTL);

        return $title;
    }

    private function searchUri(): string
    {
        $params = [
            'q' => trim((string) $this->getInput('q')),
            'hide_expired' => (bool) $this->getInput('hide_expired') === true ? '1' : '',
            'hide_local' => (bool) $this->getInput('hide_local') === true ? '1' : '',
            'priceFrom' => trim((string) $this->getInput('priceFrom')),
            'priceTo' => trim((string) $this->getInput('priceTo')),
            'sort_by' => 'new',
            'time_frame' => '0',
        ];

        return $this->lang('bridge-uri') . 'search?' . http_build_query($params)
            . '&search_fields[]=1&search_fields[]=2&search_fields[]=3';
    }

    private function groupUri(): string
    {
        $group = trim((string) $this->getInput('group'));
        $order = (string) $this->getInput('order');
        $sortBy = match ($order) {
            $this->lang('context-new') => 'new',
            default => 'temp',
        };

        $params = ['sortBy' => $sortBy];
        $subgroups = trim((string) $this->getInput('subgroups'));
        if ($subgroups !== '') {
            $params['groups'] = $subgroups;
        }

        return $this->lang('bridge-uri') . $this->lang('uri-group') . rawurlencode($group) . '?' . http_build_query($params);
    }

    private function talkUri(): string
    {
        return trim((string) $this->getInput('url'));
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $path
     */
    private function nested(array $data, array $path): string
    {
        $current = $data;
        foreach ($path as $key) {
            $next = $current[$key] ?? null;
            if (is_array($next) === false) {
                return is_string($next) === true ? trim($next) : '';
            }
            $current = $next;
        }

        return '';
    }

    private function scalar(mixed $value): string
    {
        if (is_string($value) === true) {
            return trim($value);
        }

        return is_int($value) === true || is_float($value) === true ? (string) $value : '';
    }

    private function number(mixed $value): float
    {
        if (is_int($value) === true || is_float($value) === true) {
            return (float) $value;
        }

        return is_string($value) === true && is_numeric($value) === true ? (float) $value : 0.0;
    }

    private function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
