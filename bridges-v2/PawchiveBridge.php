<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\Utils\Json;
use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function is_safe_uri;
use function matches_keyword_rules;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function render_ascii_poll;
use function sanitize_dom_element_attributes;
use function strip_invisible_unicode;
use function urljoin;

final class PawchiveBridge extends BridgeAbstract
{
    public const NAME = 'Pawchive';
    public const URI = 'https://pawchive.pw/';
    public const DESCRIPTION = 'Returns posts from Pawchive. Kemono is dead, long live the Pawchive!';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const string API_PREFIX = 'api/v1/';
    private const string API_HOST = 'pawchive.pw';

    private const int PAGE_SIZE = 50;
    private const int MAX_PAGES = 10;
    private const int MAX_POSTS = 200;
    private const int DEFAULT_POST_LIMIT = 10;
    private const int MIN_QUERY_LENGTH = 3;
    private const int THUMBNAILS_NEGATIVE_TTL = 300;
    private const int THUMBNAIL_PROBE_TIMEOUT_MS = 5000;
    private const int THUMBNAIL_PROBE_MAX_SIZE = 2097152;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = ['' => [
        'service' => [
            'name' => 'Content service',
            'type' => 'list',
            'defaultValue' => 'patreon',
            'values' => self::ACTIVE_SERVICES,
            'title' => 'Pawchive now support only Patreon and Pixiv Fanbox'
        ],
        'user' => [
            'name' => 'Creator ID',
            'type' => 'number',
            'required' => true
        ],
        'q' => [
            'name' => 'Search query',
            'type' => 'text',
            'required' => false,
            'title' => 'Search query, at least 3 characters long'
        ],
        'limit' => self::LIMIT,
        'proxy' => [
            'name' => 'Proxy profile',
            'type' => 'list',
            'values' => [
                'Direct (no proxy)' => self::DEFAULT_PROXY_PROFILE,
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
            'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to Pawchive media. Auto enables this whenever a proxy profile is selected',
        ],
        'hide_videos' => [
            'name' => 'Hide videos & attachments',
            'type' => 'checkbox',
            'title' => 'Show only image previews. Videos, full-size images and file attachments will be completely hidden',
            'defaultValue' => false
        ],
        'hide_empty' => [
            'name' => 'Hide posts without media',
            'type' => 'checkbox',
            'title' => 'Skip posts without media (text-only posts will be hidden)',
            'defaultValue' => false,
        ],
        'include_keywords' => [
            'name' => 'Include keywords',
            'type' => 'text',
            'required' => false,
            'title' => <<<'TXT'
Show ONLY posts whose title matches.
Comma-separated rules act as OR; "+" inside a rule joins words with AND.
Example: "episode, new+chapter" keeps posts with "episode" OR both "new" and "chapter".
TXT,
        ],
        'exclude_keywords' => [
            'name' => 'Exclude keywords',
            'type' => 'text',
            'required' => false,
            'title' => <<<'TXT'
Hide posts whose title matches. Same syntax as Include keywords.
Applied AFTER Include: a post must first match Include (if set), then survive Exclude.
TXT,
        ],
    ]];

    protected const LIMIT = [
        'name' => 'Limit',
        'type' => 'number',
        'required' => false,
        'defaultValue' => self::DEFAULT_POST_LIMIT,
        'title' => 'Maximum number of posts to fetch',
    ];

    private const array ACTIVE_SERVICES = [
        'Pixiv Fanbox' => 'fanbox',
        'Patreon' => 'patreon',
    ];

    private const array MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'jfif' => 'image/jpeg',
        'bmp' => 'image/bmp',
        'svg' => 'image/svg+xml',
        'tiff' => 'image/tiff',
        'tif' => 'image/tiff',
        'ico' => 'image/x-icon',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'avi' => 'video/x-msvideo',
        'mkv' => 'video/x-matroska',
        'm4v' => 'video/x-m4v',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'flac' => 'audio/flac',
        'm4a' => 'audio/mp4',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'rar' => 'application/x-rar-compressed',
        '7z' => 'application/x-7z-compressed',
        'txt' => 'text/plain',
        'psd' => 'application/x-photoshop',
    ];

    private const array CSS = [
        'image' => 'max-width:100%;height:auto;display:block;margin:0',
        'video' => 'max-width:100%;height:auto;display:block;margin:0',
        'file-link' => 'display:inline-block;margin:0;color:#0066cc;text-decoration:none',
        'url-link' => 'color:#0066cc;text-decoration:none;word-break:break-all',
        'file-container' => 'margin:10px 0',
        'external-link-container' => 'margin:10px 0;padding:10px;border:1px solid #444;border-radius:5px',
        'attachments-container' => 'margin-top:20px;padding:10px',
        'attachments-heading' => 'margin:0 0 8px 0;font-weight:bold',
        'attachments-list' => 'margin:0;padding:0;list-style:none',
        'attachments-item' => 'margin:4px 0',
        'poll' => 'padding:15px;margin:10px 0;border-left:4px solid #4a90d9',
        'poll_t' => 'margin:0 0 10px 0;font-weight:bold',
        'poll_o' => 'margin:8px 0',
        'poll_f' => 'margin:10px 0 0 0;color:#888;font-size:0.85em',
    ];

    private const array SANITIZE_TAGS_TO_REMOVE = [
        'script',
        'iframe',
        'input',
        'form',
        'head',
        'title',
        'meta',
        'link',
        'style',
        'object',
        'embed',
        'applet',
        'noscript',
        'svg',
        'math',
        'base',
        'template',
    ];

    private const array SANITIZE_ATTRIBUTES = [
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'title', 'width', 'height', 'style', 'srcset', 'sizes', 'loading', 'decoding'],
        'video' => ['controls', 'poster', 'width', 'height', 'preload', 'loop', 'muted', 'autoplay', 'playsinline', 'style'],
        'audio' => ['controls', 'src', 'preload', 'loop', 'muted', 'style'],
        'source' => ['src', 'type', 'srcset', 'sizes'],
        'p' => ['class', 'id', 'style'],
        'div' => ['class', 'id', 'style'],
        'span' => ['class', 'id', 'style'],
        'h1' => ['class', 'id', 'style'],
        'h2' => ['class', 'id', 'style'],
        'h3' => ['class', 'id', 'style'],
        'h4' => ['class', 'id', 'style'],
        'h5' => ['class', 'id', 'style'],
        'h6' => ['class', 'id', 'style'],
        'b' => ['style'],
        'i' => ['style'],
        'u' => ['style'],
        's' => ['style'],
        'em' => ['style'],
        'strong' => ['style'],
        'small' => ['style'],
        'sub' => ['style'],
        'sup' => ['style'],
        'del' => ['style'],
        'ins' => ['style'],
        'mark' => ['style'],
        'code' => ['style'],
        'pre' => ['style'],
        'blockquote' => ['style'],
        'ul' => ['style'],
        'ol' => ['style'],
        'li' => ['style'],
        'table' => ['style'],
        'thead' => ['style'],
        'tbody' => ['style'],
        'tr' => ['style'],
        'td' => ['style', 'colspan', 'rowspan'],
        'th' => ['style', 'colspan', 'rowspan'],
        'figure' => ['style'],
        'figcaption' => ['style'],
    ];

    public const CONFIGURATION = [
        'session' => [
            'required' => false,
        ],
    ];

    private const string CACHE_KEY_THUMBNAILS_AVAILABLE = 'thumbnails_available';

    private ?string $author = null;
    private ?string $authorAvatarUrl = null;

    public function getIcon(): string
    {
        return $this->authorAvatarUrl ?? parent::getIcon();
    }

    public function getURI(): string
    {
        $service = (string) $this->getInput('service');
        $user = (string) $this->getInput('user');

        if ($service === '' || $user === '') {
            return parent::getURI();
        }

        return $this->baseUri() . $service . '/user/' . $user;
    }

    public function getName(): string
    {
        return $this->author ?? parent::getName();
    }

    /**
     * @return array<string, string>|null
     */
    public function detectParameters(mixed $url): ?array
    {
        if (is_string($url) === false) {
            return null;
        }

        $re = '~^https?://(?:www\.)?' . preg_quote(self::API_HOST, '~') . '/(fanbox|patreon)/user/(\d+)(?:/post/\d+)?/?$~i';
        if (preg_match($re, $url, $m) !== 1) {
            return null;
        }

        return ['service' => strtolower($m[1]), 'user' => $m[2]];
    }

    public function collectData(): void
    {
        $service = (string) $this->getInput('service');
        $userId = (string) $this->getInput('user');
        $userPath = '/user/' . $userId;

        $profile = $this->getJson($userPath . '/profile');
        $this->author = (string) ($profile['name'] ?? 'Unknown');
        $this->authorAvatarUrl = $this->baseUri() . 'icons/' . $service . '/' . $userId;

        $queryParams = [];
        $q = trim((string) ($this->getInput('q') ?? ''));
        if ($q !== '') {
            if (mb_strlen($q, 'UTF-8') < self::MIN_QUERY_LENGTH) {
                throwClientException(sprintf('Search query must be at least %d characters long.', self::MIN_QUERY_LENGTH));
            }
            $queryParams['q'] = $q;
        }

        $hideAttachments = (bool) $this->getInput('hide_videos');
        $hideEmpty = (bool) $this->getInput('hide_empty');
        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_POST_LIMIT), 1, self::MAX_POSTS);
        $include = trim((string) ($this->getInput('include_keywords') ?? ''));
        $exclude = trim((string) ($this->getInput('exclude_keywords') ?? ''));

        $count = 0;
        $seenUids = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $params = $queryParams;
            $offset = $page * self::PAGE_SIZE;
            if ($offset > 0) {
                $params['o'] = $offset;
            }
            $queryString = $params !== [] ? '?' . http_build_query($params) : '';

            $posts = $this->getJson($userPath . $queryString);
            if ($posts === []) {
                break;
            }

            $newOnPage = 0;

            foreach ($posts as $post) {
                if ($hideEmpty === true && $this->hasMedia($post) === false) {
                    continue;
                }

                $postTitle = $this->sanitizeText((string) ($post['title'] ?? ''));
                if ($postTitle === '') {
                    $postId = $post['id'] ?? null;
                    $postTitle = $postId !== null ? 'Post ' . $postId : 'Post ?';
                }
                if ($this->isTitleFiltered($postTitle, $include, $exclude) === true) {
                    continue;
                }

                $item = $this->createItem($post, $hideAttachments);
                $uid = (string) ($item['uid'] ?? '');
                if ($uid !== '' && isset($seenUids[$uid]) === true) {
                    continue;
                }
                $seenUids[$uid] = true;
                $newOnPage++;

                $this->items[] = $item;
                $count++;

                if ($count >= $limit) {
                    break 2;
                }
            }

            if ($newOnPage === 0 || count($posts) < self::PAGE_SIZE) {
                break;
            }
        }
    }

    private function baseUri(): string
    {
        return self::URI;
    }

    private function fileBase(): string
    {
        return 'https://file.' . self::API_HOST;
    }

    private function thumbnailBase(): string
    {
        return 'https://img.' . self::API_HOST;
    }

    private function getFileUrl(string $path, ?string $filename = null): string
    {
        $url = $this->fileBase() . '/data' . $path;

        return $filename !== null ? $url . '?f=' . rawurlencode($filename) : $url;
    }

    private function getThumbnailUrl(string $path): string
    {
        return $this->thumbnailBase() . '/thumbnail/data' . $path;
    }

    private function resolveRelativeUrls(\Dom\Element $root): void
    {
        $base = rtrim($this->baseUri(), '/');
        $fileBase = $this->fileBase();

        foreach ($root->querySelectorAll('[href],[src]') as $el) {
            foreach (['href', 'src'] as $attribute) {
                $value = $el->getAttribute($attribute);
                if ($value === null || $value === '') {
                    continue;
                }

                if (str_starts_with($value, '/data/') === true) {
                    $el->setAttribute($attribute, urljoin($fileBase, $value));
                    continue;
                }

                if (str_starts_with($value, '//') === true || str_starts_with($value, '/') === true) {
                    $el->setAttribute($attribute, urljoin($base, $value));
                }
            }
        }
    }

    private function cleanFilename(?string $filename): ?string
    {
        if ($filename === null) {
            return null;
        }

        return trim(preg_replace('/[\x00-\x1F\x7F]/', '', $filename) ?? $filename);
    }

    private function cleanPath(string $path): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]/', '', $path) ?? $path);
    }

    private function getMimeType(string $filename): string
    {
        return self::MIME_TYPES[$this->getExtension($filename)] ?? 'application/octet-stream';
    }

    private function getExtension(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }

    private function isImage(string $filename): bool
    {
        return str_starts_with($this->getMimeType($filename), 'image/');
    }

    private function isVideo(string $filename): bool
    {
        return str_starts_with($this->getMimeType($filename), 'video/');
    }

    /**
     * @param array<string, mixed> $post
     */
    private function hasMedia(array $post): bool
    {
        $file = $post['file'] ?? null;
        if (is_array($file) === true && (string) ($file['path'] ?? '') !== '') {
            return true;
        }

        $attachments = $post['attachments'] ?? null;
        if (is_array($attachments) === true) {
            foreach ($attachments as $attachment) {
                if (is_array($attachment) === true && (string) ($attachment['path'] ?? '') !== '') {
                    return true;
                }
            }
        }

        $embed = $post['embed'] ?? null;
        if (is_array($embed) === true && (string) ($embed['url'] ?? '') !== '') {
            return true;
        }

        $poll = $post['poll'] ?? null;
        if (is_array($poll) === true && $poll !== []) {
            return true;
        }

        return false;
    }

    private function isTitleFiltered(string $title, string $include, string $exclude): bool
    {
        if ($include !== '' && matches_keyword_rules($title, $include) === false) {
            return true;
        }

        if ($exclude !== '' && matches_keyword_rules($title, $exclude) === true) {
            return true;
        }

        return false;
    }

    /**
     * @param list<string> $filenames
     */
    private function processTextSegments(string $html, array $filenames): string
    {
        $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }

        $inAnchor = false;
        $result = '';

        foreach ($parts as $part) {
            if (str_starts_with($part, '<') === true) {
                if (preg_match('/^<a\b/i', $part) === 1) {
                    $inAnchor = true;
                } elseif (preg_match('/^<\/a\s*>/i', $part) === 1) {
                    $inAnchor = false;
                }
                $result .= $part;
                continue;
            }

            if ($part === '') {
                continue;
            }

            foreach ($filenames as $filename) {
                $part = preg_replace('/(?<![a-zA-Z0-9])' . preg_quote($filename, '/') . '(?![a-zA-Z0-9])/i', '', $part) ?? $part;
            }

            if ($inAnchor === false) {
                $part = preg_replace_callback(
                    '/https?:\/\/[^\s<>"]+/i',
                    static function (array $m): string {
                        $url = e($m[0]);
                        return sprintf('<a href="%s" style="%s">%s</a>', $url, self::CSS['url-link'], $url);
                    },
                    $part
                ) ?? $part;
            }

            $result .= $part;
        }

        return $result;
    }

    private function sanitizeHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = parseHtmlDocument(strip_invisible_unicode($html));
        $body = $dom->querySelector('body');
        if ($body === null) {
            return '';
        }

        foreach (self::SANITIZE_TAGS_TO_REMOVE as $tag) {
            foreach ($body->querySelectorAll($tag) as $el) {
                $el->remove();
            }
        }

        $this->resolveRelativeUrls($body);

        foreach ($body->querySelectorAll('*') as $el) {
            sanitize_dom_element_attributes($el, self::SANITIZE_ATTRIBUTES);
        }

        $result = break_annoying_html_tags($body->innerHTML);

        $replacements = [
            '/<p>\s*<\/p>/i' => '',
            '/<div>\s*<\/div>/i' => '',
            '/<span>\s*<\/span>/i' => '',
            '/(<br\s*\/?>\s*){3,}/i' => '<br><br>',
            '/&nbsp;/i' => ' ',
        ];

        return trim(preg_replace(array_keys($replacements), array_values($replacements), $result) ?? $result);
    }

    private function sanitizeText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $text = strip_invisible_unicode($text);

        $replacements = [
            '/\h+/' => ' ',
            '/^\s*\n/m' => '',
            '/\n{3,}/' => "\n\n",
        ];

        return trim(preg_replace(array_keys($replacements), array_values($replacements), $text) ?? $text);
    }

    private function renderImage(string $url, string $alt): string
    {
        return sprintf(
            '<img src="%s" alt="%s" style="%s">',
            e($url),
            e($alt),
            self::CSS['image']
        );
    }

    private function renderVideo(string $url, string $mimeType): string
    {
        return sprintf(
            '<video controls style="%s"><source src="%s" type="%s">Your browser does not support the video tag.</video>',
            self::CSS['video'],
            e($url),
            e($mimeType)
        );
    }

    private function renderExternalLink(string $url): string
    {
        $escapedUrl = e($url);

        return sprintf(
            '<div style="%s"><strong>External Link:</strong><br><a href="%s" style="%s">%s</a></div>',
            self::CSS['external-link-container'],
            $escapedUrl,
            self::CSS['url-link'],
            $escapedUrl
        );
    }

    private function style(string $key): string
    {
        $css = self::CSS[$key] ?? '';

        return $css !== '' ? ' style="' . $css . '"' : '';
    }

    /**
     * @param array<string, mixed> $poll
     */
    private function renderPoll(array $poll): string
    {
        $choices = $poll['choices'] ?? [];
        if (is_array($choices) === false || $choices === []) {
            return '';
        }

        $title = $poll['title'] ?? '';
        if (is_array($title) === true) {
            $title = implode(' ', array_map(static fn(mixed $part): string => (string) $part, $title));
        }
        $title = trim((string) $title);

        $allowMultiple = (bool) ($poll['allow_multiple'] ?? false);
        $isFinished = (bool) ($poll['is_finished'] ?? false);
        $showResults = (bool) ($poll['show_results'] ?? true);
        $isResultVisible = (bool) ($poll['is_result_visible'] ?? true);

        $total = (int) ($poll['counter'] ?? 0);
        if ($total === 0) {
            foreach ($choices as $choice) {
                if (is_array($choice) === true) {
                    $total += (int) ($choice['votes'] ?? 0);
                }
            }
        }

        $resultsVisible = $isFinished === true || $showResults === true || $isResultVisible === true;

        /** @var list<array{text: string, votes: int}> $options */
        $options = [];
        foreach ($choices as $choice) {
            if (is_array($choice) === false) {
                continue;
            }

            $text = trim((string) ($choice['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $votes = (int) ($choice['votes'] ?? 0);
            if ($votes > 0) {
                $resultsVisible = true;
            }

            $options[] = ['text' => $text, 'votes' => $votes];
        }

        if ($options === []) {
            return '';
        }

        $html = '<div' . $this->style('poll') . '>';

        if ($title !== '') {
            $html .= '<p' . $this->style('poll_t') . '>' . e($title) . '</p>';
        }

        if ($resultsVisible === true) {
            $html .= render_ascii_poll($options, $total);
        } else {
            foreach ($options as $option) {
                $html .= '<div' . $this->style('poll_o') . '>' . e($option['text']) . '</div>';
            }
        }

        $footer = [];
        if ($resultsVisible === false && $total > 0) {
            $footer[] = $total . ' voters';
        }
        if ($allowMultiple === true) {
            $footer[] = 'Multiple choice';
        }
        if ($isFinished === true) {
            $footer[] = 'Finished';
        }

        if ($footer !== []) {
            $html .= '<p' . $this->style('poll_f') . '>' . implode(' &#183; ', $footer) . '</p>';
        }

        return $html . '</div>';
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
     * @return array<string, mixed>
     */
    private function getJson(string $endpoint): array
    {
        $service = (string) $this->getInput('service');
        $url = $this->baseUri() . self::API_PREFIX . $service . $endpoint;

        $headers = [];
        $session = $this->getOption('session');
        if (is_string($session) === true && trim($session) !== '') {
            $headers[] = 'Cookie: session=' . trim($session);
        }

        $profile = $this->getProfile();

        try {
            if ($profile !== self::DEFAULT_PROXY_PROFILE) {
                $body = getProtectedContents($url, $profile, [
                    'headers' => $headers,
                    'timeout' => self::PROXY_TIMEOUT_MS,
                    'cache_ttl' => self::CACHE_TIMEOUT,
                ]);
            } else {
                $curlOptions = [
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS => 0,
                ];
                $body = getContents($url, $headers, $curlOptions);
            }
            $data = Json::decode($body);
        } catch (\JsonException $e) {
            throwServerException(sprintf('Invalid JSON response from Pawchive: %s', $e->getMessage()));
        } catch (\Exception $e) {
            $this->logger?->warning(sprintf('Pawchive request failed for %s: %s', $endpoint, $e->getMessage()));
            throwServerException(sprintf('Pawchive request failed: %s', $e->getMessage()));
        }

        if (is_array($data) === false) {
            throwServerException(sprintf('Unexpected JSON type from Pawchive: %s', get_debug_type($data)));
        }

        if (isset($data['error']) === true) {
            throwServerException(sprintf('Pawchive API error: %s', (string) $data['error']));
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    private function collectFiles(array $post): array
    {
        $files = [];
        $seenPaths = [];

        $file = $post['file'] ?? null;
        if (is_array($file) === true && (string) ($file['path'] ?? '') !== '') {
            $file['name'] = $this->cleanFilename(isset($file['name']) === true ? (string) $file['name'] : null);
            $file['path'] = $this->cleanPath((string) $file['path']);
            $seenPaths[$file['path']] = true;
            $files[] = $file;
        }

        $attachments = $post['attachments'] ?? null;
        if (is_array($attachments) === true) {
            foreach ($attachments as $attachment) {
                if (is_array($attachment) === false || (string) ($attachment['path'] ?? '') === '') {
                    continue;
                }

                $attachment['name'] = $this->cleanFilename(isset($attachment['name']) === true ? (string) $attachment['name'] : null);
                $attachment['path'] = $this->cleanPath((string) $attachment['path']);

                if (isset($seenPaths[$attachment['path']]) === true) {
                    continue;
                }

                $seenPaths[$attachment['path']] = true;
                $files[] = $attachment;
            }
        }

        return $files;
    }

    /**
     * Availability probe for the hotlink mode only: when embedding is on, the
     * per-file fallback in imageSource() replaces it (media_embed_url_to_data_uri
     * returns the original URL on failure and keeps its own negative cache).
     *
     * @param list<array<string, mixed>> $files
     */
    private function thumbnailsAvailable(array $files): bool
    {
        $profile = $this->getProfile();
        $cacheKey = self::CACHE_KEY_THUMBNAILS_AVAILABLE . '_' . $this->thumbnailBase() . '_' . $profile;

        $cached = $this->loadCacheValue($cacheKey);
        if (is_bool($cached) === true) {
            return $cached;
        }

        $available = false;

        foreach ($files as $file) {
            $fileName = trim((string) ($file['name'] ?? basename((string) $file['path'])));

            if ($fileName === '' || $this->isImage($fileName) === false) {
                continue;
            }

            $thumbnailUrl = $this->getThumbnailUrl((string) $file['path']);

            if ($profile !== self::DEFAULT_PROXY_PROFILE) {
                $binary = getProtectedBinary($thumbnailUrl, $profile, [
                    'timeout' => self::THUMBNAIL_PROBE_TIMEOUT_MS,
                    'max_size' => self::THUMBNAIL_PROBE_MAX_SIZE,
                ]);
                if ($binary !== null) {
                    $available = true;
                    break;
                }
                continue;
            }

            try {
                $curlOptions = [
                    CURLOPT_RANGE => 'bytes=0-0',
                    CURLOPT_TIMEOUT => 5,
                    CURLOPT_CONNECTTIMEOUT => 3,
                ];

                $response = getContents($thumbnailUrl, [], $curlOptions, true);
                $code = $response->getCode();
                if ($code >= 200 && $code < 400) {
                    $available = true;
                    break;
                }
            } catch (\Exception $e) {
                $this->logger?->debug(sprintf('Thumbnail check failed for %s: %s', $thumbnailUrl, $e->getMessage()));
                continue;
            }
        }

        $this->saveCacheValue($cacheKey, $available, $available === true ? self::CACHE_TIMEOUT : self::THUMBNAILS_NEGATIVE_TTL);

        return $available;
    }

    /**
     * @param list<array<string, mixed>> $files
     * @return array{html: string, links: list<array{url: string, name: string}>}
     */
    private function processFiles(array $files, bool $hideAttachments): array
    {
        $contentHtml = '';
        $downloadLinks = [];
        $containerStyle = self::CSS['file-container'];
        $embed = $this->shouldEmbedImages();
        $useThumbnails = $embed === true || $this->thumbnailsAvailable($files) === true;

        foreach ($files as $file) {
            $fileName = trim((string) ($file['name'] ?? basename((string) $file['path'])));

            if ($fileName === '') {
                continue;
            }

            $fullUrl = $this->getFileUrl((string) $file['path'], $fileName);
            $isImage = $this->isImage($fileName);
            $isVideo = $this->isVideo($fileName);

            if ($isImage === true) {
                $src = $this->imageSource((string) $file['path'], $fullUrl, $useThumbnails, $embed, $hideAttachments);
                if ($src !== null) {
                    $contentHtml .= sprintf('<div style="%s">%s</div>', $containerStyle, $this->renderImage($src, $fileName));
                }

                if ($hideAttachments === false) {
                    $downloadLinks[] = ['url' => $fullUrl, 'name' => $fileName];
                }

                continue;
            }

            if ($isVideo === true) {
                if ($hideAttachments === false) {
                    $contentHtml .= sprintf('<div style="%s">%s</div>', $containerStyle, $this->renderVideo($fullUrl, $this->getMimeType($fileName)));
                    $downloadLinks[] = ['url' => $fullUrl, 'name' => $fileName];
                }

                continue;
            }

            if ($hideAttachments === false) {
                $downloadLinks[] = ['url' => $fullUrl, 'name' => $fileName];
            }
        }

        return ['html' => $contentHtml, 'links' => $downloadLinks];
    }

    /**
     * Thumbnail first, full image as fallback. In embed mode a failed thumbnail
     * fetch (the helper returns the original URL) falls through to embedding the
     * full image, so no separate availability probe is needed.
     */
    private function imageSource(string $path, string $fullUrl, bool $useThumbnails, bool $embed, bool $hideAttachments): ?string
    {
        if ($useThumbnails === true) {
            $thumbnailUrl = $this->getThumbnailUrl($path);
            if ($embed === false) {
                return $thumbnailUrl;
            }

            $embedded = $this->embedImage($thumbnailUrl);
            if ($embedded !== $thumbnailUrl) {
                return $embedded;
            }
        }

        if ($hideAttachments === true) {
            return null;
        }

        return $embed === true ? $this->embedImage($fullUrl) : $fullUrl;
    }

    /**
     * @param list<array{url: string, name: string}> $downloadLinks
     */
    private function renderAttachmentsBlock(array $downloadLinks): string
    {
        if ($downloadLinks === []) {
            return '';
        }

        $itemsHtml = '';

        foreach ($downloadLinks as $link) {
            $itemsHtml .= sprintf(
                '<li style="%s"><a href="%s" style="%s" download>%s</a></li>',
                self::CSS['attachments-item'],
                e($link['url']),
                self::CSS['file-link'],
                e($link['name'])
            );
        }

        return sprintf(
            '<div style="%s"><h4 style="%s">Attachments</h4><ul style="%s">%s</ul></div>',
            self::CSS['attachments-container'],
            self::CSS['attachments-heading'],
            self::CSS['attachments-list'],
            $itemsHtml
        );
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function createItem(array $post, bool $hideAttachments): array
    {
        $files = $this->collectFiles($post);

        $filenames = [];
        foreach ($files as $file) {
            $fileName = trim((string) ($file['name'] ?? basename((string) $file['path'])));
            if ($fileName !== '') {
                $filenames[] = $fileName;
            }
        }

        $content = $this->processTextSegments($this->sanitizeHtml((string) ($post['content'] ?? '')), $filenames);

        $postId = (string) ($post['id'] ?? '');
        $title = $this->sanitizeText((string) ($post['title'] ?? ''));
        if ($title === '') {
            $title = 'Post ' . ($postId !== '' ? $postId : '?');
        }

        $timestamp = null;
        $dateStr = $post['published'] ?? $post['added'] ?? null;
        if ($dateStr !== null) {
            $parsed = strtotime((string) $dateStr);
            if ($parsed !== false) {
                $timestamp = $parsed;
            }
        }

        $contentHtml = $content;

        $embedUrl = (string) ($post['embed']['url'] ?? '');
        if ($embedUrl !== '' && is_safe_uri($embedUrl) === true) {
            $contentHtml .= $this->renderExternalLink($embedUrl);
        }

        $processed = $this->processFiles($files, $hideAttachments);
        $contentHtml .= $processed['html'];
        $contentHtml .= $this->renderAttachmentsBlock($processed['links']);

        $poll = $post['poll'] ?? null;
        if (is_array($poll) === true && $poll !== []) {
            $contentHtml .= $this->renderPoll($poll);
        }

        return [
            'author' => $this->author,
            'content' => $contentHtml,
            'timestamp' => $timestamp,
            'title' => $title,
            'uid' => $postId !== '' ? $postId : 'pawchive-' . $title . '|' . $content,
            'uri' => $this->getURI() . '/post/' . $postId,
        ];
    }
}
