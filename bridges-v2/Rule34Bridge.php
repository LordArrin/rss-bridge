<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

final class Rule34Bridge extends GelbooruBase
{
    public const NAME = 'Rule34';
    public const URI = 'https://api.rule34.xxx/';
    public const string VIEW_URI = 'https://rule34.xxx/';
    public const DESCRIPTION = 'Returns images from rule34.xxx search';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    public const CONFIGURATION = [
        'api_key' => ['required' => true],
        'user_id' => ['required' => true],
    ];

    public const PARAMETERS = [
        'global' => [
            'q' => [
                'name' => 'Query (Tags)',
                'type' => 'text',
                'required' => true,
                'title' => 'Tags for search, separated by commas or spaces',
            ],
            'l' => [
                'name' => 'Posts limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Maximum number of posts to fetch (API hard limit is 1000)',
                'defaultValue' => 10,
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
                'title' => 'Download images and embed them as data URIs, so readers need no direct access to the site. Auto enables this whenever a proxy profile is selected',
            ],
            'exclude_ai' => [
                'name' => 'Exclude AI-generated content',
                'type' => 'checkbox',
                'defaultValue' => true,
            ],
            'hide_edited' => [
                'name' => 'Hide edited content',
                'type' => 'checkbox',
                'defaultValue' => true,
            ],
            'hide_details' => [
                'name' => 'Hide tags and source',
                'type' => 'checkbox',
                'defaultValue' => true,
            ],
        ],
        '' => [],
    ];

    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const string CREDENTIALS_HINT = 'Set api_key and user_id in the [Rule34Bridge] section of /config/.bridges and restart the container. Get the values from your account options at https://api.rule34.xxx/';

    private string $apiKey = '';
    private string $userId = '';

    public function collectData(): void
    {
        $this->apiKey = $this->credential('api_key');
        $this->userId = $this->credential('user_id');

        $missing = [];
        if ($this->apiKey === '') {
            $missing[] = 'api_key';
        }
        if ($this->userId === '') {
            $missing[] = 'user_id';
        }

        if ($missing !== []) {
            throwServerException('Rule34 API credentials are empty: ' . implode(', ', $missing) . '. ' . self::CREDENTIALS_HINT);
        }

        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            parent::collectData();
            return;
        }

        $content = getProtectedContents($this->getFullURI(), $profile, ['cache_ttl' => self::CACHE_TIMEOUT]);
        if ($content === '') {
            throwServerException('Empty response from the imageboard API');
        }

        $this->processResponse($content);

        if ($this->items === []) {
            throwClientException('No posts found for the given criteria. Check your tags.');
        }
    }

    public function getName(): string
    {
        $query = $this->normalizeQuery(self::str($this->getInput('q')));

        return $query !== '' ? $query : parent::getName();
    }

    protected function searchTags(): string
    {
        $query = $this->normalizeQuery(self::str($this->getInput('q')));

        if ((bool) $this->getInput('exclude_ai') === true) {
            $query = trim($query . ' -ai_generated');
        }

        if ((bool) $this->getInput('hide_edited') === true) {
            $query = trim($query . ' -edited -third-party_edit -edited_art');
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    protected function apiParams(): array
    {
        return [
            'api_key' => $this->apiKey,
            'user_id' => $this->userId,
        ];
    }

    /**
     * @return list<\stdClass>
     */
    protected function extractPosts(mixed $data): array
    {
        if (is_string($data) === true && $data !== '') {
            throwServerException('Rule34 API error: ' . $data);
        }

        if ($data instanceof \stdClass) {
            $success = $data->success ?? null;
            if ($success === false || $success === 'false') {
                $message = self::str($data->message ?? null);
                throwServerException('Rule34 API error: ' . ($message !== '' ? $message : 'Unknown error'));
            }
        }

        return parent::extractPosts($data);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getItemFromElement(\stdClass $element): array
    {
        $postId = self::int($element->id ?? null, 0);
        if ($postId <= 0) {
            return [];
        }

        $pageUrl = self::VIEW_URI . 'index.php?page=post&s=view&id=' . $postId;
        $hideDetails = (bool) $this->getInput('hide_details');
        $tags = self::str($element->tags ?? null);
        $author = self::str($element->owner ?? null);

        $imageUrl = self::str($element->preview_url ?? null);
        if ($imageUrl === '') {
            $imageUrl = $this->buildThumbnailURI($element);
        }

        if ($imageUrl !== '' && $this->shouldEmbedImages() === true) {
            $profile = $this->getProfile();
            $imageUrl = media_embed_url_to_data_uri(
                $imageUrl,
                $this->cache,
                self::EMBED_CACHE_TTL,
                media_embed_parse_size(self::EMBED_MAX_SIZE),
                $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
                $this->logger,
                2
            );
        }

        $title = sprintf('Image %d', $postId);
        $meta = [];

        $width = self::int($element->width ?? null, 0);
        $height = self::int($element->height ?? null, 0);
        if ($width > 0 && $height > 0) {
            $meta[] = '<strong>Dimensions:</strong> ' . $width . '&times;' . $height;
        }

        if ($hideDetails === false) {
            if ($tags !== '') {
                $meta[] = '<strong>Tags:</strong> ' . e($tags);
            }

            $source = self::sourceLine(self::str($element->source ?? null));
            if ($source !== '') {
                $meta[] = $source;
            }
        }

        $item = [
            'uri' => $pageUrl,
            'title' => $title,
            'content' => self::imageLink($imageUrl, $pageUrl, $title) . self::metaBlock($meta),
            'author' => $author !== '' ? $author : 'unknown',
        ];

        $timestamp = $this->getTimestamp($element);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        if ($hideDetails === false) {
            $categories = self::tagList($tags);
            if ($categories !== []) {
                $item['categories'] = $categories;
            }
        }

        return $item;
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf'], true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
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

    private function credential(string $name): string
    {
        $value = $this->getOption($name);

        if (is_int($value) === true) {
            return (string) $value;
        }

        return trim(self::str($value));
    }
}
