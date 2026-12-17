<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class Rule34pahealBridge extends BridgeAbstract
{
    public const NAME = 'Rule34paheal';
    public const URI = 'https://rule34.paheal.net/';
    public const DESCRIPTION = 'Returns images from rule34.paheal.net search';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const string THUMB_SELECTOR = '.shm-thumb';
    private const string THUMB_LINK_SELECTOR = '.shm-thumb-link';
    private const string POST_ID_ATTRIBUTE = 'data-post-id';
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const int DEFAULT_LIMIT = 10;
    private const array SKIPPED_TAGS = ['animated'];

    public const PARAMETERS = [
        '' => [
            't' => [
                'name' => 'Tags',
                'type' => 'text',
                'exampleValue' => 'cosplay',
                'required' => false,
                'title' => 'Tags separated by spaces or commas',
            ],
            'limit' => [
                'name' => 'Posts limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of posts to return',
            ],
            'hide_categories' => [
                'name' => 'Hide categories',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Do not include tags as RSS categories',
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to rule34.paheal.net media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function getName(): string
    {
        $tags = $this->normalizeTags((string) $this->getInput('t'));

        return $tags !== '' ? $tags : parent::getName();
    }

    public function collectData(): void
    {
        $url = $this->getFullURI();
        $html = $this->fetchHtml($url);
        if ($html === '') {
            throwServerException(sprintf('Failed to fetch %s', $url));
        }

        $dom = parseHtmlDocument($html);

        $limit = (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT);
        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        }

        $hideCategories = (bool) $this->getInput('hide_categories');
        $count = 0;

        foreach ($dom->querySelectorAll(self::THUMB_SELECTOR) as $element) {
            if ($count >= $limit) {
                break;
            }

            $tags = array_values(array_filter(
                explode(' ', $element->getAttribute('data-tags') ?? ''),
                static fn(string $tag): bool => $tag !== ''
            ));

            if ($this->hasSkippedTag(...$tags) === true) {
                continue;
            }

            $postId = $this->postId($element);
            $postUri = $this->postUri($element);
            $thumbUri = $this->thumbUri($element);

            if ($postId === 0 || $postUri === '' || $thumbUri === '') {
                continue;
            }

            if ($this->shouldEmbedImages() === true) {
                $thumbUri = $this->embedImage($thumbUri);
            }

            $item = [
                'uri' => $postUri,
                'timestamp' => time(),
                'title' => 'Image ' . $postId,
                'content' => '<a href="' . e($postUri) . '"><img src="' . e($thumbUri) . '" /></a>',
                'uid' => 'rule34paheal-' . $postId,
            ];

            if ($hideCategories === false && $tags !== []) {
                $item['categories'] = $tags;
            }

            $this->items[] = $item;
            $count++;
        }
    }

    private function getFullURI(): string
    {
        $tags = $this->normalizeTags((string) $this->getInput('t'));

        return self::URI . 'post/list/' . rawurlencode($tags) . '/1';
    }

    private function hasSkippedTag(string ...$tags): bool
    {
        return array_any($tags, fn(string $tag): bool => in_array(mb_strtolower($tag, 'UTF-8'), self::SKIPPED_TAGS, true) === true);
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

    private function fetchHtml(string $url): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url);
        }

        return getProtectedContents($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::CACHE_TIMEOUT,
        ]);
    }

    private function normalizeTags(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            return '';
        }

        $parts = preg_split('/[\s,]+/', $input, -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false || $parts === []) {
            return '';
        }

        $tags = [];
        foreach ($parts as $part) {
            $tag = trim($part);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }

        return implode(' ', $tags);
    }

    private function postId(\Dom\Element $element): int
    {
        $digits = preg_replace('/[^0-9]/', '', $element->getAttribute(self::POST_ID_ATTRIBUTE) ?? '') ?? '';

        return (int) $digits;
    }

    private function postUri(\Dom\Element $element): string
    {
        $href = $element->querySelector(self::THUMB_LINK_SELECTOR)?->getAttribute('href') ?? '';

        return $href !== '' ? urljoin(self::URI, $href) : '';
    }

    private function thumbUri(\Dom\Element $element): string
    {
        $links = $element->querySelectorAll('a');
        if ($links->length < 2) {
            return '';
        }

        $link = $links->item(1);
        if ($link instanceof \Dom\Element === false) {
            return '';
        }

        $href = $link->getAttribute('href') ?? '';

        return $href !== '' ? urljoin(self::URI, $href) : '';
    }
}
