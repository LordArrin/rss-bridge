<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function render_ascii_poll;
use function render_draftjs_to_html;
use function strip_invisible_unicode;
use function truncate;
use function video_embed_iframe;

final class BoostyBridge extends BridgeAbstract
{
    public const NAME = 'Boosty';
    public const URI = 'https://boosty.to';
    public const DESCRIPTION = 'Returns posts from Boosty (free posts and paid announcements). No auth required';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const int DEFAULT_LIMIT = 10;
    private const int MAX_LIMIT = 100;
    private const int TITLE_MAX_LENGTH = 120;
    private const string API_BASE = 'https://api.boosty.to/v1/blog/';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private const array MEDIA_TYPES = ['image' => true, 'audio_file' => true, 'file' => true, 'ok_video' => true];

    private const array CSS = [
        'paywall' => 'padding:15px;margin:10px 0;border-left:4px solid #e8a33d',
        'pt' => 'margin:0 0 10px 0;font-weight:bold',
        'pp' => 'margin:5px 0',
        'poll' => 'padding:15px;margin:10px 0;border-left:4px solid #4a90d9',
        'poll_t' => 'margin:0 0 10px 0;font-weight:bold',
        'poll_f' => 'margin:10px 0 0 0;color:#888;font-size:0.85em',
        'img' => 'max-width:100%',
        'ul' => 'margin:10px 0;padding-left:24px;list-style-type:disc',
        'ol' => 'margin:10px 0;padding-left:24px;list-style-type:decimal',
        'li' => 'margin:4px 0',
    ];

    public const PARAMETERS = [
        [
            'blog' => [
                'name' => 'Blog',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'lazy_tarts',
                'title' => 'Channel name, for example, rebel_jack from https://boosty.to/rebel_jack',
            ],
            'limit' => [
                'name' => 'Posts limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
            ],
            'hideTags' => [
                'name' => 'Hide tags',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Hide the tags list (feed categories) for this blog',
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
            'embed_images' => [
                'name' => 'Embed images',
                'type' => 'list',
                'values' => [
                    'Auto (follow proxy)' => 'auto',
                    'Always embed' => 'on',
                    'Never embed' => 'off',
                ],
                'defaultValue' => 'auto',
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to Boosty media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private string $blogName = '';
    private string $blogDisplayName = '';
    private string $blogAvatar = '';

    public function collectData(): void
    {
        $this->blogName = trim((string) $this->getInput('blog'));
        if ($this->blogName === '') {
            throwClientException('Blog name is required.');
        }

        foreach ($this->fetchPosts() as $post) {
            $item = $this->buildItem($post);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwServerException('No published posts found for this blog.');
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    private function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== self::DEFAULT_PROXY_PROFILE,
        };
    }

    private function embedImage(string $url): string
    {
        $profile = $this->getProfile();

        return media_embed_url_to_data_uri(
            $url,
            $this->cache,
            self::EMBED_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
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

    public function getName(): string
    {
        if ($this->blogDisplayName !== '') {
            return self::NAME . ': ' . $this->blogDisplayName;
        }

        $blog = $this->blogInput();
        return $blog !== '' ? self::NAME . ': ' . $blog : self::NAME;
    }

    public function getURI(): string
    {
        $blog = $this->blogInput();
        return $blog !== '' ? self::URI . '/' . rawurlencode($blog) : self::URI;
    }

    public function getIcon(): string
    {
        return $this->blogAvatar !== '' ? $this->blogAvatar : parent::getIcon();
    }

    private function blogInput(): string
    {
        return $this->blogName !== '' ? $this->blogName : trim((string) $this->getInput('blog'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchPosts(): array
    {
        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, self::MAX_LIMIT);
        $url = self::API_BASE . rawurlencode($this->blogName) . '/post/?limit=' . $limit;
        $data = Json::decode($this->fetchContents($url, ['Accept: application/json']));

        if (is_array($data) === false || is_array($data['data'] ?? null) === false) {
            throwServerException('Failed to fetch data from Boosty API');
        }

        $posts = $this->filterArrays($data['data']);
        $first = $posts[0] ?? [];
        $user = $first['user'] ?? null;
        if (is_array($user) === true) {
            $this->blogDisplayName = $this->stringField($user, 'name');
            $this->blogAvatar = $this->stringField($user, 'avatarUrl');
        }

        return $posts;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    private function buildItem(array $post): ?array
    {
        if (($post['isPublished'] ?? false) === false) {
            return null;
        }

        $paid = $this->isPaid($post);
        $title = strip_invisible_unicode($this->stringField($post, 'title'));
        $blocks = $this->filterArrays($paid === true ? ($post['teaser'] ?? []) : ($post['data'] ?? []));

        if ($title === '') {
            [$title, $blocks] = $this->extractTitle($blocks);
        }

        $postId = $this->stringField($post, 'id');
        $item = [
            'uri' => $this->getPostUrl($postId),
            'title' => ($paid === true ? '[Paid] ' : '') . $title,
            'content' => $paid === true ? $this->renderPaywall($post, $blocks) : $this->renderFree($post, $blocks),
            'author' => $this->postAuthor($post),
        ];

        if ($postId !== '') {
            $item['uid'] = $postId;
        }

        $published = (int) ($post['publishTime'] ?? 0);
        if ($published > 0) {
            $item['timestamp'] = $published;
        }

        if ((bool) $this->getInput('hideTags') === false) {
            $tags = [];
            foreach ($this->filterArrays($post['tags'] ?? []) as $tag) {
                $name = $this->stringField($tag, 'title');
                if ($name !== '') {
                    $tags[] = $name;
                }
            }
            if ($tags !== []) {
                $item['categories'] = $tags;
            }
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function postAuthor(array $post): string
    {
        $author = $this->blogDisplayName !== '' ? $this->blogDisplayName : $this->blogName;
        $user = $post['user'] ?? null;
        if (is_array($user) === true) {
            $name = $this->stringField($user, 'name');
            if ($name !== '') {
                $author = $name;
            }
        }

        return $author;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function isPaid(array $post): bool
    {
        return ($post['subscriptionLevel'] ?? null) !== null || (int) ($post['price'] ?? 0) > 0;
    }

    private function isMediaType(string $type): bool
    {
        return isset(self::MEDIA_TYPES[$type]);
    }

    private function getPostUrl(string $postId): string
    {
        return self::URI . '/' . rawurlencode($this->blogName) . '/posts/' . rawurlencode($postId);
    }

    /**
     * Derive a title from the first non-empty text block. The body is only trimmed
     * when a real sentence boundary exists, so short posts keep their content.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function extractTitle(array $blocks): array
    {
        foreach ($blocks as $index => $block) {
            if ($this->stringField($block, 'type') !== 'text') {
                continue;
            }

            $data = $this->decodeDraftjs($this->stringField($block, 'content'));
            if ($data === null) {
                continue;
            }

            $text = strip_invisible_unicode(trim($this->scalarText($data[0])));
            if ($text === '') {
                continue;
            }

            if (preg_match('/^.*?[.!?…](?=\s|$)/us', $text, $match) === 1) {
                $sentence = $match[0];
                $rest = $this->draftjsSlice($data, mb_strlen($sentence, 'UTF-8'));
                if ($rest === null) {
                    unset($blocks[$index]);
                } else {
                    $blocks[$index]['content'] = $rest;
                }

                return [$sentence, array_values($blocks)];
            }

            return [truncate($text, self::TITLE_MAX_LENGTH), $blocks];
        }

        return ['Untitled', $blocks];
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decodeDraftjs(string $json): ?array
    {
        if ($json === '') {
            return null;
        }

        try {
            $data = Json::decode($json);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) === true && isset($data[0]) === true ? $data : null;
    }

    /**
     * Drop the first $charOffset characters and shift the Draft.js style ranges,
     * which are expressed in UTF-16LE code units (astral chars count as two).
     *
     * @param array<array-key, mixed> $data
     */
    private function draftjsSlice(array $data, int $charOffset): ?string
    {
        $text = $this->scalarText($data[0]);
        $rest = ltrim(mb_substr($text, $charOffset, null, 'UTF-8'));
        if ($rest === '') {
            return null;
        }

        $removed = mb_substr($text, 0, $charOffset, 'UTF-8');
        $astral = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $removed, $matches);
        $units = mb_strlen($removed, 'UTF-8') + ($astral !== false ? $astral : 0);
        $data[0] = $rest;

        if (isset($data[2]) === true && is_array($data[2]) === true) {
            $styles = [];
            foreach ($data[2] as $style) {
                if (is_array($style) === false || count($style) < 3) {
                    continue;
                }

                $start = (int) ($style[1] ?? 0);
                $length = (int) ($style[2] ?? 0);
                if ($start >= $units) {
                    $styles[] = [$style[0], $start - $units, $length];
                } elseif ($start + $length > $units) {
                    $styles[] = [$style[0], 0, $start + $length - $units];
                }
            }
            $data[2] = $styles;
        }

        return Json::encode($data, false);
    }

    /**
     * @param array<string, mixed> $post
     * @param list<array<string, mixed>> $blocks
     */
    private function renderPaywall(array $post, array $blocks): string
    {
        $out = $this->renderBlocks($blocks, true);
        $out .= '<div' . $this->style('paywall') . '><p' . $this->style('pt') . '>This post requires payment</p>';

        $level = $post['subscriptionLevel'] ?? null;
        if (is_array($level) === true) {
            $name = $this->stringField($level, 'name');
            $out .= '<p' . $this->style('pp') . '><strong>Subscription:</strong> ' . e($name !== '' ? $name : 'Unknown') . '</p>';
            $price = $this->price($level['currencyPrices'] ?? null);
            if ($price !== null) {
                $out .= '<p' . $this->style('pp') . '><strong>Price:</strong> ' . e($price) . '/month</p>';
            }
        } else {
            $price = $this->price($post['currencyPrices'] ?? null, $post['price'] ?? null);
            if ($price !== null) {
                $out .= '<p' . $this->style('pp') . '><strong>Price:</strong> ' . e($price) . '</p>';
            }
        }

        $out .= '<p' . $this->style('pp') . '><a href="' . e($this->getPostUrl($this->stringField($post, 'id'))) . '">View original post</a></p>';

        return $out . '</div>';
    }

    /**
     * @param array<string, mixed> $post
     * @param list<array<string, mixed>> $blocks
     */
    private function renderFree(array $post, array $blocks): string
    {
        $out = $this->renderBlocks($blocks, false);
        $poll = $post['poll'] ?? null;
        if (is_array($poll) === true && $poll !== []) {
            $out .= $this->renderPoll($poll);
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function renderBlocks(array $blocks, bool $teaser): string
    {
        $out = '';
        $buffer = [];

        foreach ($blocks as $block) {
            $type = $this->stringField($block, 'type');

            if ($teaser === true && $type === 'image' && $this->stringField($block, 'rendition') === 'teaser_auto_background') {
                continue;
            }

            if ($type === 'text') {
                if ($this->stringField($block, 'modificator') === 'BLOCK_END') {
                    $out .= $this->flushBuffer($buffer);
                    $buffer = [];
                    continue;
                }

                $rendered = render_draftjs_to_html($this->stringField($block, 'content'));
                if ($rendered !== '') {
                    $buffer[] = $rendered;
                }
                continue;
            }

            if ($type === 'link') {
                $rendered = $this->renderLink($block);
                if ($rendered !== '') {
                    $buffer[] = $rendered;
                }
                continue;
            }

            $out .= $this->flushBuffer($buffer);
            $buffer = [];

            if ($type === 'list') {
                $out .= $this->renderList($block);
            } elseif ($this->isMediaType($type) === true) {
                $out .= $this->renderMedia($block);
            }
        }

        return $out . $this->flushBuffer($buffer);
    }

    /**
     * @param list<string> $buffer
     */
    private function flushBuffer(array $buffer): string
    {
        return $buffer !== [] ? '<p>' . implode('', $buffer) . '</p>' : '';
    }

    /**
     * @param array<string, mixed> $block
     */
    private function renderList(array $block): string
    {
        $tag = $this->stringField($block, 'style') === 'ordered' ? 'ol' : 'ul';
        $items = $this->filterArrays($block['items'] ?? []);
        if ($items === []) {
            return '';
        }

        $inner = $this->renderListItems($items, $tag);
        return $inner !== '' ? '<' . $tag . $this->style($tag) . '>' . $inner . '</' . $tag . '>' : '';
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function renderListItems(array $items, string $tag): string
    {
        $out = '';
        foreach ($items as $item) {
            $content = $this->listItemContent($item);
            $nested = $this->renderListItems($this->filterArrays($item['items'] ?? []), $tag);
            if ($content === '' && $nested === '') {
                continue;
            }

            $out .= '<li' . $this->style('li') . '>' . $content . $nested . '</li>';
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function listItemContent(array $item): string
    {
        $out = '';
        foreach ($this->filterArrays($item['data'] ?? []) as $block) {
            $type = $this->stringField($block, 'type');
            if ($type === 'text') {
                $out .= render_draftjs_to_html($this->stringField($block, 'content'));
            } elseif ($type === 'link') {
                $out .= $this->renderLink($block);
            } elseif ($this->isMediaType($type) === true) {
                $out .= $this->renderMedia($block);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $block
     */
    private function renderLink(array $block): string
    {
        $url = $this->stringField($block, 'url');
        if ($url === '') {
            return '';
        }

        $title = render_draftjs_to_html($this->stringField($block, 'content'));
        return '<a href="' . e($url) . '">' . ($title !== '' ? $title : e($url)) . '</a>';
    }

    /**
     * @param array<string, mixed> $block
     */
    private function renderMedia(array $block): string
    {
        $type = $this->stringField($block, 'type');
        $url = $this->stringField($block, 'url');
        $preview = $this->stringField($block, 'preview');
        if ($preview === '') {
            $preview = $this->stringField($block, 'defaultPreview');
        }

        if ($type === 'ok_video') {
            $player = video_embed_iframe($url);
            if ($player !== '') {
                return $player;
            }
        }

        if ($type === 'image' || $type === 'ok_video') {
            $src = $type === 'image' && $url !== '' ? $url : $preview;
            if ($src !== '') {
                if ($this->shouldEmbedImages() === true) {
                    $src = $this->embedImage($src);
                }
                $img = '<img src="' . e($src) . '"' . $this->style('img') . ' alt="">';
                if ($type === 'ok_video' && $url !== '') {
                    $img = '<a href="' . e($url) . '">' . $img . '</a>';
                }

                return '<p>' . $img . '</p>';
            }
        }

        if ($url === '') {
            return '';
        }

        $title = $this->stringField($block, 'title');
        if ($title === '') {
            $title = $this->stringField($block, 'track');
        }
        $artist = $this->stringField($block, 'artist');
        $label = $artist !== '' ? $artist . ' - ' . ($title !== '' ? $title : 'File') : ($title !== '' ? $title : 'File');

        return '<p><a href="' . e($url) . '">' . e($label) . '</a></p>';
    }

    /**
     * @param array<string, mixed> $poll
     */
    private function renderPoll(array $poll): string
    {
        $options = [];
        foreach ($this->filterArrays($poll['options'] ?? []) as $option) {
            $options[] = [
                'text' => $this->stringField($option, 'text'),
                'votes' => (int) ($option['counter'] ?? 0),
            ];
        }

        if ($options === []) {
            return '';
        }

        $out = '<div' . $this->style('poll') . '>';
        $title = $this->scalarText($poll['title'] ?? '', ' ');
        if ($title !== '') {
            $out .= '<p' . $this->style('poll_t') . '>' . e($title) . '</p>';
        }

        $out .= render_ascii_poll($options, (int) ($poll['counter'] ?? 0));

        $footer = [];
        if (($poll['isMultiple'] ?? false) === true) {
            $footer[] = 'Multiple choice';
        }
        if (($poll['isFinished'] ?? false) === true) {
            $footer[] = 'Finished';
        }
        if ($footer !== []) {
            $out .= '<p' . $this->style('poll_f') . '>' . e(implode(' · ', $footer)) . '</p>';
        }

        return $out . '</div>';
    }

    private function price(mixed $currencyPrices, mixed $fallback = null): ?string
    {
        if (is_array($currencyPrices) === true) {
            foreach (['RUB', 'USD'] as $currency) {
                $value = $currencyPrices[$currency] ?? null;
                if (is_scalar($value) === true && (string) $value !== '') {
                    return $value . ' ' . $currency;
                }
            }
        }

        return is_scalar($fallback) === true ? (string) $fallback : null;
    }

    private function style(string $key): string
    {
        $css = self::CSS[$key] ?? '';
        return $css !== '' ? ' style="' . $css . '"' : '';
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        return is_string($value) === true ? trim($value) : '';
    }

    private function scalarText(mixed $value, string $glue = ''): string
    {
        if (is_array($value) === true) {
            $parts = [];
            foreach ($value as $part) {
                if (is_scalar($part) === true) {
                    $parts[] = (string) $part;
                }
            }

            return implode($glue, $parts);
        }

        return is_scalar($value) === true ? (string) $value : '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filterArrays(mixed $value): array
    {
        if (is_array($value) === false) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $item): bool => is_array($item) === true));
    }
}
