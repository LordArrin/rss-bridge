<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class TheBellBridge extends BridgeAbstract
{
    public const NAME = 'The Bell';
    public const URI = 'https://thebell.io';
    public const DESCRIPTION = 'Returns latest articles from news site The Bell';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string API_URL = 'https://thebell.io/api/v2/graphql';
    private const int TIMESTAMP_DIVISOR = 1000;
    private const string STORAGE_PATH = '/storage_v';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [[
        'category' => [
            'name' => 'Category',
            'type' => 'list',
            'title' => 'Category slug (news, morning-news, exclusive, etc)',
            'values' => [
                'Все' => null,
                'Новости' => 'news',
                'Утренняя рассылка' => 'morning-news',
                'Вечерняя рассылка' => 'evening-news',
                'Итоги недели' => 'itogi-nedeli',
                'Технорассылка' => 'rassylka-o-tehnologiyah',
                'Bell.Инвестиции' => 'bell-investitsii',
                'Истории' => 'istorii',
                'Эксклюзив' => 'exclusive',
                'Расследование' => 'rassledovanie',
                'The Bell объясняет' => 'the-bell-obyasnyaet',
                'Это Осетинская' => 'eto-osetinskaya',
            ],
        ],
        'limit' => self::LIMIT + [
            'defaultValue' => 20,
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
            'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to thebell.io media. Auto enables this whenever a proxy profile is selected',
        ],
    ]];

    public const array TEST_DETECT_PARAMETERS = [
        'https://thebell.io/category/exclusive' => ['category' => 'exclusive'],
        'https://thebell.io/' => [],
    ];

    public function getName(): string
    {
        $category = $this->getInput('category');
        if ($category !== null && $category !== '') {
            $values = array_filter(self::PARAMETERS[0]['category']['values'], fn(?string $v): bool => $v !== null);
            $labels = array_flip($values);
            $label = $labels[$category] ?? $category;
            return self::NAME . ' - ' . $label;
        }

        return self::NAME;
    }

    public function collectData(): void
    {
        $limit = (int)$this->getInput('limit');
        $category = $this->getInput('category');

        $query = <<<'GQL'
query GetLatestArticles($first: Int!, $category: String) {
  published_posts(
    first: $first
    orderBy: "published_at"
    orderDirection: "DESC"
    category: $category
  ) {
    edges {
      node {
        id
        title
        subtitle
        slug
        published_at
        content
        authors {
          ... on Author {
            name_ru
            name_en
          }
        }
        categories {
          ... on Category {
            title
          }
        }
        tags {
          ... on Tag {
            title
          }
        }
      }
    }
  }
}
GQL;

        $variables = [
            'first' => $limit,
        ];

        if ($category !== null && $category !== '') {
            $variables['category'] = $category;
        }

        $response = $this->fetchGraphql($query, $variables);

        $data = json_decode($response, true);
        if (is_array($data) === false) {
            throwServerException('Invalid JSON response from API');
        }

        $edges = $data['data']['published_posts']['edges'] ?? [];
        if (is_array($edges) === false) {
            return;
        }

        foreach ($edges as $edge) {
            if (is_array($edge) === false || isset($edge['node']) === false) {
                continue;
            }

            $node = $edge['node'];
            if (is_array($node) === false) {
                continue;
            }

            $id = $node['id'] ?? null;
            $title = $node['title'] ?? '';
            $slug = $node['slug'] ?? '';
            $publishedAt = $node['published_at'] ?? null;
            $content = $node['content'] ?? '';

            if ($id === null || $title === '' || $slug === '') {
                continue;
            }

            $authors = $this->extractAuthors($node['authors'] ?? []);
            $categories = $this->extractTitles($node['categories'] ?? []);
            $tags = $this->extractTitles($node['tags'] ?? []);

            $timestamp = null;
            if (is_numeric($publishedAt) === true) {
                $timestamp = (int)((int)$publishedAt / self::TIMESTAMP_DIVISOR);
            }

            $processedContent = $this->processContent($content);
            $processedContent = $this->embedContentImages($processedContent);

            $this->items[] = [
                'uid' => (string)$id,
                'title' => $title,
                'uri' => self::URI . '/' . rawurlencode($slug),
                'timestamp' => $timestamp,
                'author' => $authors !== '' ? $authors : null,
                'content' => $processedContent,
                'categories' => array_merge($categories, $tags),
            ];
        }
    }

    /**
     * @return array<string, string>|null
     */
    public function detectParameters(mixed $url): ?array
    {
        if (is_string($url) === false) {
            return null;
        }

        if (preg_match('/^https?:\/\/thebell\.io\/category\/([\w-]+)/i', $url, $m) === 1) {
            return ['category' => $m[1]];
        }

        if (preg_match('/^https?:\/\/thebell\.io(\/|$)/i', $url) === 1) {
            return [];
        }

        return null;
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
     * @param array<string, mixed> $variables
     */
    private function fetchGraphql(string $query, array $variables): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents(
                self::API_URL,
                ['Content-Type: application/json'],
                [
                    CURLOPT_CUSTOMREQUEST => 'POST',
                    CURLOPT_POSTFIELDS => json_encode([
                        'query' => $query,
                        'variables' => $variables,
                    ]),
                ]
            );
        }

        $url = self::API_URL . '?query=' . rawurlencode($query) . '&variables=' . rawurlencode((string) json_encode($variables));

        return getProtectedContents($url, $profile, [
            'headers' => ['Content-Type: application/json', 'X-Apollo-Operation-Name: GetLatestArticles'],
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::CACHE_TIMEOUT,
        ]);
    }

    private function embedContentImages(string $html): string
    {
        if ($html === '' || $this->shouldEmbedImages() === false) {
            return $html;
        }

        try {
            $dom = parseHtmlDocument($html);
        } catch (\Throwable $e) {
            $this->logger?->warning('thebell: could not parse content for image embedding: ' . $e->getMessage());
            return $html;
        }

        foreach ($dom->querySelectorAll('img[src]') as $img) {
            $src = $img->getAttribute('src') ?? '';
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }
            $img->setAttribute('src', $this->embedImage(urljoin(self::URI, $src)));
        }

        $body = $dom->querySelector('body');
        return $body->innerHTML ?? $html;
    }

    /**
     * @param list<array<string, mixed>> $authors
     */
    private function extractAuthors(array $authors): string
    {
        $names = [];

        foreach ($authors as $author) {
            if (is_array($author) === false) {
                continue;
            }

            $nameRu = $author['name_ru'] ?? '';
            $nameEn = $author['name_en'] ?? '';

            if ($nameRu !== '') {
                $names[] = $nameRu;
            } elseif ($nameEn !== '') {
                $names[] = $nameEn;
            }
        }

        return implode(', ', $names);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<string>
     */
    private function extractTitles(array $items): array
    {
        $titles = [];

        foreach ($items as $item) {
            if (is_array($item) === false) {
                continue;
            }

            $title = $item['title'] ?? '';
            if ($title !== '') {
                $titles[] = $title;
            }
        }

        return $titles;
    }

    private function processContent(string $content): string
    {
        if ($content === '') {
            return '';
        }

        return str_replace(self::STORAGE_PATH, self::URI . self::STORAGE_PATH, $content);
    }
}
