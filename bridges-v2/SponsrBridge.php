<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class SponsrBridge extends BridgeAbstract
{
    public const NAME = 'Sponsr';
    public const URI = 'https://sponsr.ru/';
    public const DESCRIPTION = 'Returns posts from Sponsr (free posts and paid announcements). No auth required';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        0 => [
            'author_url' => [
                'name' => 'Author URL or ID',
                'type' => 'text',
                'required' => true,
                'title' => 'Channel name, for example, rebel_jack from https://sponsr.ru/rebel_jack, or full URL',
                'exampleValue' => 'rebel_jack',
            ],
        ],
    ];

    private const string MEDIA_URL_DEFAULT = 'https://media.sponsr.ru';

    private const array JUNK_SELECTORS = ['script', 'style', 'noscript'];

    private const array CSS = [
        'img' => 'display:block; float:none; clear:both; max-width:100%; height:auto; margin:12px 0;',
        'p' => 'margin:8px 0; text-align:left;',
        'ul' => 'display:block; float:none; clear:both; list-style-type:disc; margin:8px 0; padding-left:24px;',
        'ol' => 'display:block; float:none; clear:both; list-style-type:decimal; margin:8px 0; padding-left:24px;',
        'li' => 'display:list-item; margin:4px 0; text-align:left;',
        'quote' => 'border-left:4px solid #ccc; margin:12px 0; padding:4px 12px;',
        'heading' => 'margin:16px 0 8px 0; text-align:left;',
        'code' => 'font-family:monospace; font-size:13px;',
    ];

    private string $feedTitle = '';
    private string $feedIcon = '';
    private string $authorSlug = '';
    private string $mediaUrl = self::MEDIA_URL_DEFAULT;

    public function collectData(): void
    {
        $input = $this->getInput('author_url');

        if ($input === null || $input === '') {
            throwClientException('Author URL or ID is required');
        }

        $authorSlug = $this->normalizeAuthorSlug((string) $input);
        if ($authorSlug === '') {
            throwClientException('Invalid author URL or ID format');
        }

        $this->authorSlug = $authorSlug;
        $authorUrl = self::URI . $authorSlug . '/';

        $dom = getSimpleHTMLDOM($authorUrl);

        $nextDataScript = $dom->getElementById('__NEXT_DATA__');
        if ($nextDataScript === null) {
            throwServerException('Could not find __NEXT_DATA__ script');
        }

        try {
            $jsonData = Json::decode(trim($nextDataScript->textContent ?? ''));
        } catch (\JsonException $e) {
            throwServerException('Could not parse post data: ' . $e->getMessage());
        }

        $pageProps = self::arr(self::arr($jsonData)['props'] ?? null)['pageProps'] ?? null;
        $posts = self::arr(self::arr($pageProps)['posts'] ?? null)['list'] ?? null;
        if (is_array($posts) === false) {
            throwServerException('Could not parse post data');
        }

        if ($posts === []) {
            throwServerException('No posts found. The page layout may have changed.');
        }

        $project = self::arr(self::arr($pageProps)['project'] ?? null);
        $this->feedTitle = self::scalar($project['project_title'] ?? null);
        if ($this->feedTitle === '') {
            $this->feedTitle = 'Sponsr.ru';
        }

        $mediaUrl = self::scalar(self::arr($pageProps)['mediaURL'] ?? null);
        $this->mediaUrl = $mediaUrl !== '' ? $mediaUrl : self::MEDIA_URL_DEFAULT;

        $this->feedIcon = $this->resolveIcon($dom, $project);

        $levels = [];
        foreach (self::arr(self::arr($pageProps)['projectLevels'] ?? null) as $level) {
            $level = self::arr($level);
            $levelId = self::int($level['id'] ?? null, 0);
            if ($levelId > 0) {
                $levels[$levelId] = [
                    'name' => self::scalar($level['level_name'] ?? null),
                    'price' => self::scalar($level['level_price'] ?? null),
                ];
            }
        }

        foreach ($posts as $post) {
            $post = self::arr($post);
            $postId = self::scalar($post['id'] ?? null);
            $postTitle = self::scalar($post['title'] ?? null);
            if ($postId === '' || $postTitle === '') {
                continue;
            }

            $content = $this->buildPostContent($post, $postTitle, $levels);

            $item = [
                'title' => $postTitle,
                'uri' => $authorUrl . $postId . '/',
                'content' => $content,
                'uid' => 'sponsr-' . $postId,
            ];

            $date = self::scalar($post['date'] ?? null);
            $timestamp = $date !== '' ? strtotime($date) : false;
            if ($timestamp !== false && $timestamp > 0) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No posts could be extracted. The page layout may have changed.');
        }
    }

    /**
     * @param array<array-key, mixed> $post
     * @param array<int, array{name: string, price: string}> $levels
     */
    private function buildPostContent(array $post, string $postTitle, array $levels): string
    {
        $content = '';

        $image = self::scalar($post['image'] ?? null);
        if ($image !== '') {
            $imageUrl = urljoin($this->mediaUrl, $image);
            $content .= '<p style="' . self::CSS['p'] . '"><img src="' . e($imageUrl) . '" alt="' . e($postTitle) . '" style="' . self::CSS['img'] . '" loading="lazy"></p>';
        }

        $seconds = self::int($post['duration_video'] ?? null, 0);
        if ($seconds <= 0) {
            $seconds = self::int($post['duration_podcast'] ?? null, 0);
        }

        if ($seconds > 0) {
            $hours = intdiv($seconds, 3600);
            $minutes = intdiv($seconds % 3600, 60);
            $durationText = '';
            if ($hours > 0) {
                $durationText .= $hours . ' hour' . ($hours > 1 ? 's' : '') . ' ';
            }
            $durationText .= $minutes . ' minute' . ($minutes !== 1 ? 's' : '');
            $content .= '<p style="' . self::CSS['p'] . '"><strong>Duration:</strong> ' . e($durationText) . '</p>';
        }

        $bodyHtml = self::scalar(self::arr($post['text'] ?? null)['text'] ?? null);
        if ($bodyHtml === '') {
            $bodyHtml = self::scalar($post['teaser'] ?? null);
        }

        if ($bodyHtml !== '') {
            $content .= $this->renderPostHtml($bodyHtml);
        }

        if ((bool) ($post['available'] ?? false) === false) {
            $content .= '<p style="' . self::CSS['p'] . '"><strong>This post requires payment</strong></p>';

            $level = $levels[self::int($post['level_id'] ?? null, 0)] ?? null;
            if ($level !== null) {
                if ($level['name'] !== '') {
                    $content .= '<p style="' . self::CSS['p'] . '">Subscription: ' . e($level['name']) . '</p>';
                }
                if ($level['price'] !== '') {
                    $content .= '<p style="' . self::CSS['p'] . '">Price: ' . e($level['price']) . ' RUB/month</p>';
                }
            }

            $postPrice = self::scalar($post['price'] ?? null);
            if ($postPrice !== '') {
                $content .= '<p style="' . self::CSS['p'] . '">Price: ' . e($postPrice) . ' RUB</p>';
            }
        }

        return $content;
    }

    private function renderPostHtml(string $html): string
    {
        $body = parseHtmlFragment($html)?->querySelector('body');
        if ($body === null) {
            return '';
        }

        foreach ($body->querySelectorAll(implode(', ', self::JUNK_SELECTORS)) as $junk) {
            $junk->remove();
        }

        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href !== '') {
                $link->setAttribute('href', urljoin(self::URI, $href));
            }
            $link->setAttribute('rel', 'noopener');
        }

        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '') {
                $img->remove();
                continue;
            }

            $img->setAttribute('src', urljoin($this->mediaUrl, $src));
            $img->removeAttribute('width');
            $img->removeAttribute('height');
            $img->removeAttribute('srcset');
            $img->setAttribute('style', self::CSS['img']);
            $img->setAttribute('loading', 'lazy');
        }

        foreach ($body->querySelectorAll('*') as $element) {
            $element->removeAttribute('class');
            $element->removeAttribute('id');

            $style = match ($element->localName) {
                'p' => self::CSS['p'],
                'ul' => self::CSS['ul'],
                'ol' => self::CSS['ol'],
                'li' => self::CSS['li'],
                'blockquote' => self::CSS['quote'],
                'h2', 'h3', 'h4' => self::CSS['heading'],
                'pre', 'code' => self::CSS['code'],
                'img' => self::CSS['img'],
                default => '',
            };

            if ($style !== '') {
                $element->setAttribute('style', $style);
            } else {
                $element->removeAttribute('style');
            }
        }

        return break_annoying_html_tags($body->innerHTML, true);
    }

    /**
     * @param array<array-key, mixed> $project
     */
    private function resolveIcon(\Dom\HTMLDocument $dom, array $project): string
    {
        $avatarImg = $dom->querySelector('.ant-avatar-image img');
        $src = $avatarImg !== null ? trim($avatarImg->getAttribute('src') ?? '') : '';
        if ($src !== '') {
            return $src;
        }

        $logo = self::scalar(self::arr($project['logo'] ?? null)['1x'] ?? null);

        return $logo !== '' ? urljoin($this->mediaUrl, $logo) : '';
    }

    private function normalizeAuthorSlug(string $input): string
    {
        $input = trim($input);

        if (preg_match('#^[a-zA-Z0-9_]+$#', $input) === 1) {
            return $input;
        }

        if (preg_match('~^https?://(?:www\.)?sponsr\.ru/([a-zA-Z0-9_]+)(?:[/?#].*)?$~', $input, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    public function getName(): string
    {
        if ($this->feedTitle !== '') {
            return $this->feedTitle;
        }

        return self::NAME;
    }

    public function getURI(): string
    {
        if ($this->authorSlug !== '') {
            return self::URI . $this->authorSlug . '/';
        }

        return self::URI;
    }

    public function getIcon(): string
    {
        if ($this->feedIcon !== '') {
            return $this->feedIcon;
        }

        return parent::getIcon();
    }

    private static function scalar(mixed $value): string
    {
        if (is_string($value) === true) {
            return $value;
        }

        return is_int($value) === true || is_float($value) === true ? (string) $value : '';
    }

    private static function int(mixed $value, int $default): int
    {
        if (is_int($value) === true) {
            return $value;
        }

        return is_string($value) === true && is_numeric($value) === true ? (int) $value : $default;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }
}
