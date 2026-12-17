<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

final class ThreadsBridge extends BridgeAbstract
{
    public const NAME = 'Threads';
    public const URI = 'https://www.threads.com/';
    public const DESCRIPTION = "Say more with Threads — Instagram's new text app.";
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'By username' => [
            'u' => [
                'name' => 'username',
                'required' => true,
                'exampleValue' => 'zuck',
                'title' => 'Insert a user name',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Specify number of posts to fetch',
                'defaultValue' => 5,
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
                'title' => 'Download images server-side and embed them as data URIs in the content, so readers need no direct access to Threads media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const int THREAD_CODE_LENGTH = 11;
    private const string USERNAME_REGEX = '/^(https?:\/\/)?(www\.)?threads\.com\/(@)?([^\/?\n]+)/';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private ?string $feedName = null;

    public function getName(): string
    {
        if ($this->feedName !== null && $this->feedName !== '') {
            return $this->feedName;
        }

        return parent::getName();
    }

    /**
     * @return array{context: string, u: string}|null
     */
    public function detectParameters(?string $url): ?array
    {
        if ($url === null) {
            return null;
        }

        if (preg_match(self::USERNAME_REGEX, $url, $matches) === 1) {
            return [
                'context' => 'By username',
                'u' => urldecode($matches[4]),
            ];
        }

        return null;
    }

    public function getURI(): string
    {
        $username = $this->getInput('u');
        if ($username !== null && $username !== '') {
            return self::URI . '@' . $username;
        }

        return parent::getURI();
    }

    public function collectData(): void
    {
        $html = $this->fetchContents($this->getURI());

        $dom = parseHtmlDocument($html);

        $jsonBlobs = iterator_to_array($dom->querySelectorAll('script[type="application/json"]'));

        $gatheredPosts = [];
        $limit = (int)($this->getInput('limit') ?? 5);

        foreach ($jsonBlobs as $jsonBlob) {
            if ($jsonBlob instanceof \Dom\Element === false) {
                continue;
            }

            $jsonText = $jsonBlob->textContent ?? '';
            if ($jsonText === '') {
                continue;
            }

            $jsonData = json_decode($jsonText, true);
            if ($jsonData === null) {
                continue;
            }

            $posts = $this->recursiveFind($jsonData, 'post');

            foreach ($posts as $post) {
                if (is_array($post) === false) {
                    continue;
                }

                if (isset($post['code']) === false) {
                    continue;
                }

                $candidateCode = (string)$post['code'];

                if (strlen($candidateCode) !== self::THREAD_CODE_LENGTH) {
                    continue;
                }

                if (isset($gatheredPosts[$candidateCode]) === true) {
                    continue;
                }

                $gatheredPosts[$candidateCode] = [
                    'code' => $candidateCode,
                    'taken_at' => $post['taken_at'] ?? null,
                ];

                if (count($gatheredPosts) >= $limit) {
                    break 2;
                }
            }
        }

        $ogTitle = $dom->querySelector('meta[property="og:title"]');
        if ($ogTitle !== null) {
            $titleContent = $ogTitle->getAttribute('content') ?? '';
            if ($titleContent !== '') {
                $this->feedName = html_entity_decode($titleContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        foreach ($gatheredPosts as $postData) {
            $code = $postData['code'];
            $postUrl = $this->getURI() . '/post/' . $code;

            $articleHtml = $this->fetchContents($postUrl);

            $articleDom = parseHtmlDocument($articleHtml);

            $ogType = $articleDom->querySelector('meta[property="og:type"]');
            if ($ogType === null) {
                continue;
            }

            $typeContent = $ogType->getAttribute('content') ?? '';
            if ($typeContent !== 'article') {
                continue;
            }

            $ogDescription = $articleDom->querySelector('meta[property="og:description"]');
            if ($ogDescription === null) {
                continue;
            }

            $description = $ogDescription->getAttribute('content') ?? '';
            if ($description === '') {
                continue;
            }

            $ogTitle = $articleDom->querySelector('meta[property="og:title"]');
            $author = '';
            if ($ogTitle !== null) {
                $author = html_entity_decode(
                    $ogTitle->getAttribute('content') ?? '',
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );
            }

            $item = [];
            $item['uri'] = $postUrl;
            $item['title'] = $description;
            $item['content'] = e($description);
            $item['author'] = $author !== '' ? $author : null;

            $ogImage = $articleDom->querySelector('meta[property="og:image"]');
            if ($ogImage !== null) {
                $imageUrl = $ogImage->getAttribute('content') ?? '';
                if ($imageUrl !== '') {
                    $imageUrl = html_entity_decode($imageUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $item['enclosures'] = [$imageUrl];
                    if ($this->shouldEmbedImages() === true) {
                        $item['content'] .= '<p><img src="' . e($this->embedImage($imageUrl)) . '" alt=""></p>';
                    }
                }
            }

            if (isset($postData['taken_at']) === true) {
                $item['timestamp'] = (int)$postData['taken_at'];
            }

            $this->items[] = $item;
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

    /**
     * @return list<mixed>
     */
    private function recursiveFind(mixed $haystack, string $needle): array
    {
        $found = [];

        if (is_array($haystack) === false && is_object($haystack) === false) {
            return $found;
        }

        $haystackArray = is_array($haystack) === true ? $haystack : (array) $haystack;

        $iterator = new \RecursiveArrayIterator(
            $haystackArray,
            \RecursiveArrayIterator::CHILD_ARRAYS_ONLY
        );
        $recursive = new \RecursiveIteratorIterator(
            $iterator,
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($recursive as $key => $value) {
            if ($key === $needle) {
                $found[] = $value;
            }
        }

        return $found;
    }
}
