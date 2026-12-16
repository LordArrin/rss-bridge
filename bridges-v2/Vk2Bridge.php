<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\VKClient;

use function break_annoying_html_tags;
use function e;
use function is_safe_uri;

final class Vk2Bridge extends BridgeAbstract
{
    public const NAME = 'VK';
    public const URI = 'https://vk.ru';
    public const DESCRIPTION = 'Returns posts from the public feed. Needs personal API key';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 900;

    private const int DEFAULT_POST_LIMIT = 10;
    private const int MAX_TITLE_LENGTH = 60;
    private const int MAX_PREVIEW_LENGTH = 200;
    private const int MIN_TITLE_SPACE_POS = 30;
    private const int MAX_PAGES = 5;
    private const int POST_CACHE_TTL = 604800;

    private const string NOTICE_STYLE = 'margin:8px 0;padding:8px 12px;border-left:3px solid #cc0000';
    private const string META_STYLE = 'margin:8px 0;font-size:0.9em;color:#666';

    private const string HASHTAG_PATTERN = '/(?<![\w&=\/#])#([\p{L}\p{N}_]+)(?:@[\p{L}\p{N}_.]+)?/u';
    private const string RESTRICTED_TITLE_PATTERN = '/^(?:видео недоступно|видео удалено|video unavailable|video is unavailable|video deleted)$/u';
    private const string VIDEO_PLACEHOLDER_PATH = '/images/video/thumbs/';
    private const string URL_REGEX = '/^https?:\/\/(?:www\.|m\.)?vk\.ru\/([a-zA-Z0-9_.]+)\/?$/i';

    private const array SYSTEM_PAGES = [
        'video', 'audio', 'photos', 'messages', 'feed', 'friends', 'groups', 'settings',
        'login', 'reg', 'restore', 'im', 'mail', 'news', 'search', 'apps', 'games',
        'gifts', 'support', 'write', 'wall', 'board', 'albums', 'docs', 'topics',
        'public', 'event', 'market', 'contacts', 'about', 'reviews', 'edit',
    ];

    public const PARAMETERS = [
        [
            'u' => [
                'name' => 'Name of group or profile',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'rebel_jack',
                'title' => 'Name from URL. Example: rebel_jack from https://vk.ru/rebel_jack',
            ],
            'hide_reposts' => [
                'name' => 'Hide reposts',
                'type' => 'checkbox',
                'title' => 'Check this box to hide reposts from feed items',
            ],
            'limit' => [
                'name' => 'Number of posts',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_POST_LIMIT,
            ],
        ],
    ];

    /** @var array<int, string> */
    private array $ownerNames = [];
    private ?string $pageName = null;
    private ?string $iconUrl = null;

    /** @var array<string, string> */
    private array $photoDescriptions = [];

    private ?VKClient $vkClient = null;

    public function getURI(): string
    {
        $u = (string) $this->getInput('u');

        return $u !== '' ? self::URI . '/' . $u : parent::getURI();
    }

    public function getName(): string
    {
        return $this->pageName ?? parent::getName();
    }

    public function getIcon(): string
    {
        return $this->iconUrl ?? parent::getIcon();
    }

    /**
     * @return array<string, string>|null
     */
    public function detectParameters(mixed $url): ?array
    {
        if (is_string($url) === false || preg_match(self::URL_REGEX, $url, $m) === 0 || isset($m[1]) === false) {
            return null;
        }
        $name = strtolower($m[1]);
        if (in_array($name, self::SYSTEM_PAGES, true) === true) {
            return null;
        }
        return ['u' => $m[1]];
    }

    public function collectData(): void
    {
        $client = $this->vk();

        $owner = $client->resolveOwner((string) $this->getInput('u'));
        $ownerId = $owner['ownerId'];
        if ($owner['iconUrl'] !== null) {
            $this->iconUrl = $owner['iconUrl'];
        }

        $targetCount = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_POST_LIMIT), 1, VKClient::MAX_COUNT);
        $posts = $this->collectPosts($client, $ownerId, $targetCount);

        if ($posts === []) {
            $hideReposts = (bool) $this->getInput('hide_reposts');
            throwServerException($hideReposts === true ? 'No original posts found after filtering reposts.' : 'No posts found in the feed.');
        }

        $this->generateFeed($posts, $ownerId);

        $groupName = (string) $this->getInput('u');
        if ($groupName !== '') {
            $this->processArticlesFromPosts($posts, $ownerId, $groupName);
        }
    }

    private function vk(): VKClient
    {
        if ($this->vkClient === null) {
            if ($this->cache === null || $this->logger === null) {
                throwServerException('Cache and logger are required for VK API requests');
            }
            $this->vkClient = new VKClient($this->cache, $this->logger);
        }
        return $this->vkClient;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectPosts(VKClient $client, int $ownerId, int $targetCount): array
    {
        $hideReposts = (bool) $this->getInput('hide_reposts');
        $regular = [];
        $pinned = [];
        $seen = [];
        $offset = 0;

        for (
            $page = 0;
            ($page < self::MAX_PAGES) === true && (count($regular) < $targetCount) === true;
            $page++
        ) {
            $batchSize = clamp($targetCount - count($regular) + 10, 10, VKClient::MAX_COUNT);

            $wall = $client->fetchWall($ownerId, $batchSize, $offset);
            $this->cacheOwnerData($wall, $ownerId);
            $items = $wall['items'];

            if ($items === []) {
                break;
            }

            foreach ($items as $post) {
                if ($this->skipPost($post, $hideReposts) === true) {
                    continue;
                }

                $key = ($post['owner_id'] ?? 0) . '_' . ($post['id'] ?? 0);
                if (isset($seen[$key]) === true) {
                    continue;
                }
                $seen[$key] = true;

                if (($post['is_pinned'] ?? 0) === 1) {
                    $pinned[] = $post;
                    continue;
                }

                $regular[] = $post;
            }

            $offset += count($items);

            if ((count($items) < $batchSize) === true) {
                break;
            }
        }

        $selected = array_slice($regular, 0, $targetCount);

        $oldest = array_last($selected);
        $cutoff = is_array($oldest) === true ? (int) ($oldest['date'] ?? 0) : 0;

        foreach ($pinned as $post) {
            if ((int) ($post['date'] ?? 0) >= $cutoff) {
                $selected[] = $post;
            }
        }

        usort($selected, static fn(array $a, array $b): int => ($b['date'] ?? 0) <=> ($a['date'] ?? 0));

        return array_slice($selected, 0, $targetCount);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function skipPost(array $post, bool $hideReposts): bool
    {
        if (($post['marked_as_ads'] ?? 0) === 1) {
            return true;
        }

        if ($hideReposts === true && $this->isRepost($post) === true) {
            return true;
        }

        return ($post['is_deleted'] ?? false) === true
            && trim((string) ($post['text'] ?? '')) === ''
            && ($post['attachments'] ?? []) === [];
    }

    /**
     * @param array{items: list<array<string, mixed>>, profiles: list<array<string, mixed>>, groups: list<array<string, mixed>>} $wall
     */
    private function cacheOwnerData(array $wall, int $ownerId): void
    {
        foreach ($wall['profiles'] as $profile) {
            $id = $profile['id'] ?? null;
            if (is_int($id) === false) {
                continue;
            }
            $this->ownerNames[$id] = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
            if ($id === $ownerId) {
                $photo = $profile['photo_100'] ?? $profile['photo_50'] ?? null;
                if (is_string($photo) === true && $photo !== '') {
                    $this->iconUrl = $photo;
                }
            }
        }

        foreach ($wall['groups'] as $group) {
            $gid = $group['id'] ?? null;
            if (is_int($gid) === false) {
                continue;
            }
            $id = -$gid;
            $this->ownerNames[$id] = (string) ($group['name'] ?? 'Unknown');
            if ($id === $ownerId) {
                $photo = $group['photo_200'] ?? $group['photo_100'] ?? $group['photo_50'] ?? null;
                if (is_string($photo) === true && $photo !== '') {
                    $this->iconUrl = $photo;
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $posts
     */
    private function fetchPhotoDescriptions(array $posts): void
    {
        $photoKeys = [];

        foreach ($posts as $post) {
            foreach ($post['attachments'] ?? [] as $attachment) {
                if (is_array($attachment) === false || ($attachment['type'] ?? '') !== 'photo') {
                    continue;
                }
                $p = $attachment['photo'] ?? [];
                if (is_array($p) === false) {
                    continue;
                }
                $oid = $p['owner_id'] ?? null;
                $pid = $p['id'] ?? null;
                if (is_int($oid) === false || is_int($pid) === false || $oid === 0 || $pid === 0) {
                    continue;
                }

                $key = $oid . '_' . $pid;
                $accessKey = $p['access_key'] ?? null;
                if (is_string($accessKey) === true && $accessKey !== '') {
                    $key .= '_' . $accessKey;
                }
                $photoKeys[] = $key;
            }
        }

        if ($photoKeys === []) {
            return;
        }

        foreach ($this->vk()->fetchPhotoTexts($photoKeys) as $key => $text) {
            $this->photoDescriptions[$key] = $text;
        }
    }

    /**
     * @param list<array<string, mixed>> $posts
     */
    private function generateFeed(array $posts, int $ownerId): void
    {
        $this->fetchPhotoDescriptions($posts);

        foreach ($posts as $post) {
            $displayPost = $this->isRepost($post) === true ? $post['copy_history'][0] : $post;
            if (is_array($displayPost) === false) {
                continue;
            }

            $uri = $this->getPostURI($displayPost);

            $cacheKey = 'vk2_post_v3_' . md5(
                $uri . '|' . ($displayPost['date'] ?? '') . '|' . ($displayPost['edited'] ?? '')
            );
            $cachedItem = $this->loadCacheValue($cacheKey);

            if (is_array($cachedItem) === true) {
                $this->items[] = $cachedItem;
                continue;
            }

            $isDeleted = ($displayPost['is_deleted'] ?? false) === true;
            $isDonut = $this->isDonutPost($displayPost);

            $content = $this->generateContentFromPost($displayPost, true, $isDonut === false);
            if ($isDonut === true) {
                $content = $this->renderDonutNotice($uri) . $content;
            }
            if ($isDeleted === true) {
                $content = '<p><em>[Deleted]</em></p>' . $content;
            }
            $content .= $this->renderGeo($displayPost);

            $item = [
                'content' => $content,
                'author' => $this->postAuthor($displayPost, $ownerId),
                'title' => ($isDeleted === true ? '[Deleted] ' : '') . ($isDonut === true ? '[Donut] ' : '') . $this->getTitle($displayPost),
                'uri' => $uri,
                'uid' => sprintf('vk:wall%d_%d', $displayPost['owner_id'] ?? 0, $displayPost['id'] ?? 0),
            ];

            $timestamp = $displayPost['date'] ?? null;
            if (is_int($timestamp) === true) {
                $item['timestamp'] = $timestamp;
            }

            $categories = $this->extractHashtags((string) ($displayPost['text'] ?? ''));
            if ($categories !== []) {
                $item['categories'] = $categories;
            }

            $this->saveCacheValue($cacheKey, $item, self::POST_CACHE_TTL);
            $this->items[] = $item;
        }

        if (isset($this->ownerNames[$ownerId]) === true) {
            $this->pageName = $this->ownerNames[$ownerId];
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    private function postAuthor(array $post, int $ownerId): string
    {
        $signerId = $post['signer_id'] ?? null;
        if (is_int($signerId) === true && $signerId > 0 && isset($this->ownerNames[$signerId]) === true) {
            return $this->ownerNames[$signerId];
        }

        $fromId = (int) ($post['from_id'] ?? $post['owner_id'] ?? 0);

        return $fromId !== $ownerId ? ($this->ownerNames[$fromId] ?? 'Unknown') : '';
    }

    /**
     * @param array<string, mixed> $post
     */
    private function isRepost(array $post): bool
    {
        return isset($post['copy_history'][0]) === true;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function isDonutPost(array $post): bool
    {
        $donut = $post['donut'] ?? null;
        if (is_array($donut) === false) {
            return false;
        }

        $flag = $donut['is_donut'] ?? false;

        return $flag === true || $flag === 1;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function getPostURI(array $post): string
    {
        $uri = sprintf(
            'https://vk.ru/wall%d_%d',
            $post['owner_id'] ?? 0,
            $post['id'] ?? 0
        );
        if (isset($post['reply_post_id']) === false) {
            return $uri;
        }
        $threadId = $post['parents_stack'][0] ?? $post['reply_post_id'];
        return sprintf('%s?reply=%d&thread=%d', $uri, $post['id'] ?? 0, $threadId);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function getTitle(array $post): string
    {
        [$title] = $this->splitFirstLine($this->removeHashtags((string) ($post['text'] ?? '')));
        if ($title !== '') {
            return $title;
        }
        foreach ($post['attachments'] ?? [] as $attachment) {
            if (is_array($attachment) === false) {
                continue;
            }
            $t = $this->getAttachmentTitle($attachment);
            if ($t !== '') {
                return $t;
            }
        }
        return 'untitled';
    }

    private function renderDonutNotice(string $uri): string
    {
        return sprintf(
            '<p style="%s"><strong>VK Donut:</strong> available to paid subscribers only. <a href="%s" target="_blank" rel="noopener noreferrer">Open on VK</a></p>',
            self::NOTICE_STYLE,
            $this->e($uri)
        );
    }

    /**
     * @param array<string, mixed> $post
     */
    private function renderGeo(array $post): string
    {
        $geo = $post['geo'] ?? null;
        if (is_array($geo) === false) {
            return '';
        }

        $label = '';
        $place = $geo['place'] ?? null;
        if (is_array($place) === true) {
            $placeTitle = $place['title'] ?? null;
            $placeAddress = $place['address'] ?? null;
            $title = is_string($placeTitle) === true ? trim($placeTitle) : '';
            $address = is_string($placeAddress) === true ? trim($placeAddress) : '';

            $label = $title;
            if ($address !== '' && $address !== $title) {
                $label = $label !== '' ? $label . ', ' . $address : $address;
            }
        }

        if ($label === '') {
            $coordinates = $geo['coordinates'] ?? null;
            $label = is_string($coordinates) === true ? trim($coordinates) : '';
        }

        if ($label === '') {
            return '';
        }

        return sprintf('<p style="%s">Location: %s</p>', self::META_STYLE, $this->e($label));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function generateContentFromPost(array $post, bool $extractTitle = true, bool $renderAttachments = true): string
    {
        $text = $this->removeHashtags((string) ($post['text'] ?? ''));
        if ($extractTitle === true) {
            [, $text] = $this->splitFirstLine($text);
        }

        $text = trim($text);
        $ret = '';

        if ($text !== '') {
            $placeholders = [];
            $counter = 0;

            $text = $this->applyPlaceholders(
                $text,
                $placeholders,
                $counter,
                '/\[([^\]|]+)\|([^\]]+)\]/u',
                fn(array $m): string => $this->resolveVkLink(trim((string) $m[1]), $m[2])
            );

            $text = $this->applyPlaceholders(
                $text,
                $placeholders,
                $counter,
                '~(https?://[^\s<|]+)|((?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}(?:/[^\s<|]*)?)~i',
                function (array $m): ?string {
                    if (($m[1] ?? '') !== '') {
                        return $this->safeLink($m[1], $m[1]);
                    }
                    if (($m[2] ?? '') !== '') {
                        return $this->safeLink('https://' . $m[2], $m[2]);
                    }
                    return null;
                }
            );

            $ret = $this->e($text);
            if ($placeholders !== []) {
                $ret = str_replace(array_keys($placeholders), array_values($placeholders), $ret);
            }
            $ret = '<p>' . nl2br($ret) . '</p>';
        }

        if ($renderAttachments === true) {
            foreach ($post['attachments'] ?? [] as $attachment) {
                if (is_array($attachment) === false) {
                    continue;
                }
                $ret .= $this->renderAttachment($attachment);
            }
        }

        return $ret;
    }

    private function removeHashtags(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $cleaned = preg_replace(self::HASHTAG_PATTERN, '', $text) ?? $text;
        $cleaned = preg_replace('/^[ \t]+$/m', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[ \t]{2,}/', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\n{3,}/', "\n\n", $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    /**
     * @return list<string>
     */
    private function extractHashtags(string $text): array
    {
        if ($text === '' || preg_match_all(self::HASHTAG_PATTERN, $text, $matches) === false) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitFirstLine(string $text): array
    {
        $lines = explode("\n", $text);
        $meaningfulIndex = null;

        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && $this->isLinkOnly($trimmed) === false) {
                $meaningfulIndex = $i;
                break;
            }
        }

        if ($meaningfulIndex === null) {
            return ['', $text];
        }

        $originalLine = trim($lines[$meaningfulIndex]);
        $cleanLine = preg_replace('/\[([^\]|]+)\|([^\]]+)\]/u', '$2', $originalLine);

        $cleanLine ??= $originalLine;

        if (trim($cleanLine) === '') {
            return ['', $text];
        }

        [$titlePart, $urlRemainder] = $this->cutAtFirstUrl($cleanLine);

        if ($titlePart === '') {
            return ['', $text];
        }

        if (mb_strlen($titlePart) <= self::MAX_TITLE_LENGTH) {
            if ($urlRemainder !== '') {
                $lines[$meaningfulIndex] = $urlRemainder;
            } else {
                unset($lines[$meaningfulIndex]);
                $lines = array_values($lines);
            }
            return [$titlePart, implode("\n", $lines)];
        }

        [$title, $remainder] = $this->truncateWithEllipsis($titlePart, self::MAX_TITLE_LENGTH);

        if ($urlRemainder !== '') {
            $remainder .= ' ' . $urlRemainder;
        }

        $lines[$meaningfulIndex] = $remainder;
        return [$title, implode("\n", $lines)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function truncateWithEllipsis(string $text, int $maxLength): array
    {
        $cut = mb_substr($text, 0, $maxLength);
        $lastSpace = mb_strrpos($cut, ' ');
        $cutPos = ($lastSpace !== false && $lastSpace > self::MIN_TITLE_SPACE_POS) ? $lastSpace : $maxLength;
        return [mb_substr($text, 0, $cutPos) . '...', '...' . trim(mb_substr($text, $cutPos))];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function cutAtFirstUrl(string $text): array
    {
        if (preg_match('~\s+https?://~iu', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = $m[0][1];
            return [rtrim(trim(substr($text, 0, $pos)), ':;,'), trim(substr($text, $pos))];
        }

        if (preg_match('~\s+(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}/~iu', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = $m[0][1];
            return [rtrim(trim(substr($text, 0, $pos)), ':;,'), trim(substr($text, $pos))];
        }

        return [trim($text), ''];
    }

    /**
     * @param array<string, string> $placeholders
     */
    private function applyPlaceholders(string $text, array &$placeholders, int &$counter, string $pattern, callable $resolver): string
    {
        $result = preg_replace_callback($pattern, function (array $m) use (&$placeholders, &$counter, $resolver): string {
            $html = $resolver($m);
            if ($html === null) {
                return $m[0];
            }
            $marker = "___VK_PH_{$counter}___";
            $placeholders[$marker] = $html;
            $counter++;
            return $marker;
        }, $text);

        return $result ?? $text;
    }

    private function resolveVkLink(string $target, string $linkText): string
    {
        if (preg_match('/^https?:\/\//i', $target) === 1) {
            return $this->safeLink($target, $linkText);
        }
        if (preg_match('/^(id|club|public|wall|post|event|market)([\-0-9_]+)$/i', $target, $tm) === 1) {
            return $this->safeLink('https://vk.ru/' . strtolower($tm[1]) . $tm[2], $linkText);
        }
        return $this->safeLink('https://vk.ru/' . $target, $linkText);
    }

    private function isLinkOnly(string $line): bool
    {
        $line = trim($line);
        if ($line === '') {
            return false;
        }
        return preg_match('~^(https?://[^\s]+|[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}(?:/[^\s]*)?)$~i', $line) === 1;
    }

    /**
     * @param array<string, mixed> $attachment
     */
    private function renderAttachment(array $attachment): string
    {
        return $this->describeAttachment($attachment)['html'];
    }

    /**
     * @param array<string, mixed> $attachment
     * @return array{title: string, html: string}
     */
    private function describeAttachment(array $attachment): array
    {
        $type = (string) ($attachment['type'] ?? '');
        $d = $attachment[$type] ?? [];

        return match ($type) {
            'photo' => ['title' => 'Photo', 'html' => $this->renderPhoto($d)],
            'video' => ['title' => $this->videoAttachmentTitle($d), 'html' => $this->renderVideo($d)],
            'clip' => ['title' => $this->clipAttachmentTitle($d), 'html' => $this->renderClip($d)],
            'audio' => ['title' => 'Music: ' . ($d['artist'] ?? '') . ' - ' . ($d['title'] ?? ''), 'html' => $this->renderAudio($d)],
            'doc' => ['title' => 'Document: ' . ($d['title'] ?? ''), 'html' => $this->renderDocAttachment($d)],
            'link' => ['title' => $this->linkAttachmentTitle($d), 'html' => $this->renderLinkAttachment($d)],
            'note' => ['title' => '', 'html' => $this->renderNote($d)],
            'poll' => ['title' => 'Poll: ' . ($d['question'] ?? ''), 'html' => $this->renderPoll($d)],
            'album' => ['title' => 'Album: ' . ($d['title'] ?? ''), 'html' => $this->renderAlbum($d)],
            'article' => ['title' => 'Article: ' . ($d['title'] ?? ''), 'html' => $this->renderArticle($d)],
            'wall' => ['title' => 'Attached post', 'html' => $this->renderWall($d)],
            'market' => ['title' => 'Product: ' . ($d['title'] ?? ''), 'html' => $this->renderMarket($d)],
            'audio_playlist' => ['title' => 'Playlist: ' . ($d['title'] ?? ''), 'html' => $this->renderAudioPlaylist($d)],
            'video_playlist' => ['title' => 'Video playlist: ' . ($d['title'] ?? ''), 'html' => $this->renderVideoPlaylist($d)],
            'podcast' => ['title' => 'Podcast: ' . ($d['podcast_title'] ?? $d['title'] ?? ''), 'html' => $this->renderPodcast($d)],
            'event' => ['title' => 'Event: ' . ($d['text'] ?? ''), 'html' => $this->renderEvent($d)],
            'graffiti' => ['title' => 'Graffiti', 'html' => $this->renderGraffiti($d)],
            'group' => ['title' => 'Group: ' . ($d['name'] ?? ''), 'html' => $this->renderGroup($d)],
            'donut_link' => ['title' => 'VK Donut', 'html' => $this->renderDonutLink($d)],
            'textlive', 'textpost', 'textpost_publish' => ['title' => 'Text: ' . ($d['title'] ?? ''), 'html' => $this->renderTextBroadcast($d)],
            'situational_theme' => ['title' => (string) ($d['title'] ?? ''), 'html' => $this->renderSituationalTheme($d)],
            'sticker' => ['title' => 'Sticker', 'html' => $this->renderSticker($d)],
            default => ['title' => '', 'html' => "<p>Unknown attachment type: {$this->e($type)}</p>"],
        };
    }

    /**
     * @param array<string, mixed> $attachment
     */
    private function getAttachmentTitle(array $attachment): string
    {
        return $this->describeAttachment($attachment)['title'];
    }

    /**
     * @param array<string, mixed> $d
     */
    private function videoAttachmentTitle(array $d): string
    {
        if ($this->isVideoRestricted($d) === true) {
            return 'Video (restricted)';
        }

        $title = (string) ($d['title'] ?? '');

        return $this->isClipTitle($title) === true ? 'Clip: ' . $this->cleanClipTitle($title) : 'Video: ' . $title;
    }

    /**
     * @param array<string, mixed> $d
     */
    private function clipAttachmentTitle(array $d): string
    {
        if ($this->isVideoRestricted($d) === true) {
            return 'Clip (restricted)';
        }

        return 'Clip: ' . $this->cleanClipTitle((string) ($d['title'] ?? ''));
    }

    /**
     * @param array<string, mixed> $d
     */
    private function linkAttachmentTitle(array $d): string
    {
        return $this->isPlaylistUrl((string) ($d['url'] ?? '')) === true ? 'Playlist: ' . ($d['title'] ?? '') : 'Link: ' . ($d['title'] ?? '');
    }

    /**
     * @param array<string, mixed> $d
     */
    private function isVideoRestricted(array $d): bool
    {
        if (($d['is_private'] ?? 0) === 1) {
            return true;
        }

        $restriction = $d['restriction'] ?? null;
        if (is_array($restriction) === true && $restriction !== []) {
            return true;
        }

        $title = mb_strtolower(trim((string) ($d['title'] ?? '')), 'UTF-8');
        if ($title !== '' && preg_match(self::RESTRICTED_TITLE_PATTERN, $title) === 1) {
            return true;
        }

        $images = $d['image'] ?? null;
        if (is_array($images) === true) {
            foreach ($images as $image) {
                if (is_array($image) === false) {
                    continue;
                }
                $url = $image['url'] ?? null;
                if (is_string($url) === true && str_contains($url, self::VIDEO_PLACEHOLDER_PATH) === true) {
                    return true;
                }
            }
        }

        return false;
    }

    private function renderRestrictedMedia(string $kind, string $url): string
    {
        return sprintf(
            '<p style="%s"><strong>%s:</strong> restricted on VK (subscribers-only or private). <a href="%s" target="_blank" rel="noopener noreferrer">Open on VK</a></p>',
            self::NOTICE_STYLE,
            $this->e($kind),
            $this->e($url)
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function videoUrl(array $d, string $kind): string
    {
        $url = 'https://vk.ru/' . $kind . ($d['owner_id'] ?? 0) . '_' . ($d['id'] ?? 0);
        $accessKey = $d['access_key'] ?? null;
        if (is_string($accessKey) === true && $accessKey !== '') {
            $url .= '?access_key=' . rawurlencode($accessKey);
        }

        return $url;
    }

    private function isClipTitle(string $title): bool
    {
        return mb_stripos($title, 'Клип ') === 0;
    }

    private function cleanClipTitle(string $title): string
    {
        if ($this->isClipTitle($title) === true) {
            return trim(mb_substr($title, mb_strlen('Клип ')));
        }
        return $title;
    }

    private function isPlaylistUrl(string $url): bool
    {
        return str_contains($url, 'audio_playlist');
    }

    private function normalizePlaylistUrl(string $url): string
    {
        if (preg_match('/act=audio_playlist(-?\d+)_(\d+)/', $url, $m) === 1) {
            return "https://vk.ru/music/playlist/{$m[1]}_{$m[2]}";
        }
        return $url;
    }

    /**
     * @param array<string, mixed> $d
     */
    private function formatDurationResolution(array $d): string
    {
        $duration = (int) ($d['duration'] ?? 0);
        $dur = $duration > 0 ? ' (' . gmdate('i:s', $duration) . ')' : '';
        $w = (int) ($d['width'] ?? 0);
        $h = (int) ($d['height'] ?? 0);
        $res = ($w > 0 && $h > 0) === true ? " ({$w}x{$h})" : '';
        return $dur . $res;
    }

    /**
     * @param list<array<string, mixed>> $sizes
     */
    private function getLargestImageUrl(array $sizes): string
    {
        if ($sizes === []) {
            return '';
        }
        usort($sizes, static fn(array $a, array $b): int => ($b['width'] ?? 0) <=> ($a['width'] ?? 0));
        return (string) ($sizes[0]['url'] ?? '');
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderPhoto(array $d): string
    {
        $key = ($d['owner_id'] ?? 0) . '_' . ($d['id'] ?? 0);
        $alt = $d['text'] ?? ($this->photoDescriptions[$key] ?? '');
        return "<p>{$this->image($this->getLargestImageUrl($d['sizes'] ?? []), $alt)}</p>";
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderVideo(array $d): string
    {
        $title = (string) ($d['title'] ?? 'Video');
        if ($this->isClipTitle($title) === true) {
            return $this->renderClip($d);
        }

        if ($this->isVideoRestricted($d) === true) {
            return $this->renderRestrictedMedia('Video', $this->videoUrl($d, 'video'));
        }

        $isLive = ($d['live'] ?? 0) === 1;
        $suffix = $this->formatDurationResolution($d);

        if ($isLive === true) {
            $labels = ['waiting' => 'Scheduled', 'started' => 'LIVE', 'finished' => 'Ended', 'failed' => 'Failed', 'upcoming' => 'Upcoming'];
            $status = $labels[$d['live_status'] ?? ''] ?? ($d['live_status'] ?? 'unknown');
            $title = "[{$status}] {$title}";
            if (($d['spectators'] ?? 0) > 0) {
                $title .= " ({$d['spectators']} viewers)";
            }
        } else {
            $title = "Video: {$title}{$suffix}";
        }

        return $this->renderLinkCard($this->videoUrl($d, 'video'), $title, $this->getLargestImageUrl($d['image'] ?? []));
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderClip(array $d): string
    {
        if ($this->isVideoRestricted($d) === true) {
            return $this->renderRestrictedMedia('Clip', $this->videoUrl($d, 'clip'));
        }

        $title = $this->cleanClipTitle((string) ($d['title'] ?? 'Clip'));
        $title = "Clip: {$title}" . $this->formatDurationResolution($d);

        return $this->renderLinkCard($this->videoUrl($d, 'clip'), $title, $this->getLargestImageUrl($d['image'] ?? []));
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderAudio(array $d): string
    {
        $url = 'https://vk.ru/audio' . ($d['owner_id'] ?? 0) . '_' . ($d['id'] ?? 0);
        $dur = ($d['duration'] ?? 0) > 0 ? ' (' . gmdate('i:s', $d['duration']) . ')' : '';
        return $this->renderLinkCard($url, 'Music: ' . ($d['artist'] ?? '') . ' - ' . ($d['title'] ?? '') . $dur);
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderDocAttachment(array $d): string
    {
        if (($d['ext'] ?? '') === 'gif') {
            $imgUrl = (string) ($d['url'] ?? '');
            $alt = $d['title'] ?? 'Document';
            return "<p>{$this->image($imgUrl, $alt)}</p>";
        }

        $url = $d['url'] ?? '#';
        $title = 'Document: ' . ($d['title'] ?? 'Document');
        return "<p>{$this->link($url, $title)}</p>";
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderLinkAttachment(array $d): string
    {
        $url = str_replace('https://m.vk.ru', 'https://vk.ru', $d['url'] ?? '#');
        $normalized = $this->normalizePlaylistUrl($url);
        $isPlaylist = $normalized !== $url;
        $url = $normalized;
        $img = ($isPlaylist === false && isset($d['photo']['sizes']) === true) ? $this->getLargestImageUrl($d['photo']['sizes']) : '';
        $title = $isPlaylist === true ? 'Playlist: ' . ($d['title'] ?? $url) : ($d['title'] ?? $url);
        return $this->renderLinkCard($url, $title, $img);
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderNote(array $d): string
    {
        return $this->renderLinkCard($d['view_url'] ?? '#', $d['title'] ?? 'Note');
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderAlbum(array $d): string
    {
        return $this->renderLinkCard(
            'https://vk.ru/album' . ($d['owner_id'] ?? 0) . '_' . ($d['id'] ?? 0),
            'Album: ' . ($d['title'] ?? ''),
            $this->getLargestImageUrl($d['thumb']['sizes'] ?? [])
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderArticle(array $d): string
    {
        return $this->renderLinkCard(
            $d['view_url'] ?? '#',
            $d['title'] ?? 'Article',
            $this->getLargestImageUrl($d['photo']['sizes'] ?? [])
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderMarket(array $d): string
    {
        $price = $d['price']['text'] ?? '';
        $display = $price !== '' ? ($d['title'] ?? 'Product') . ' - ' . $price : ($d['title'] ?? 'Product');
        $img = (string) ($d['thumb_photo'] ?? '');
        return $this->renderLinkCard($d['url'] ?? '#', $display, $img);
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderWall(array $d): string
    {
        $text = $d['text'] ?? '';
        $preview = mb_substr($text, 0, self::MAX_PREVIEW_LENGTH);
        if (mb_strlen($text) > self::MAX_PREVIEW_LENGTH) {
            $preview .= '...';
        }
        return '<p><strong>Attached post:</strong><br>' . $this->linkHtml($this->getPostURI($d), $this->e($preview)) . '</p>';
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderPoll(array $d): string
    {
        $question = $this->e($d['question'] ?? 'Poll');
        $answers = $d['answers'] ?? [];
        $totalVotes = (int) ($d['votes'] ?? 0);

        $lines = [];
        $lines[] = "Poll: {$question}";
        $lines[] = '';

        foreach ($answers as $answer) {
            $text = $this->e($answer['text'] ?? '');
            $rate = (float) ($answer['rate'] ?? 0);
            $votes = (int) ($answer['votes'] ?? 0);

            $filled = clamp((int) round($rate / 5), 0, 20);
            $bar = str_repeat('#', $filled) . str_repeat('.', 20 - $filled);

            $rateFormatted = rtrim(rtrim(number_format($rate, 1, '.', ''), '0'), '.');

            $lines[] = "{$rateFormatted}% {$text}";
            $lines[] = "[{$bar}] {$votes} votes";
            $lines[] = '';
        }

        $footer = "Total votes: {$totalVotes}";

        if (($d['anonymous'] ?? false) !== false) {
            $footer .= ' · Anonymous';
        }
        if (($d['multiple'] ?? false) !== false) {
            $footer .= ' · Multiple choice';
        }
        if (($d['closed'] ?? false) !== false) {
            $footer .= ' · Closed';
        } elseif (($d['end_date'] ?? 0) > 0) {
            $footer .= ' · Ends ' . date('Y-m-d', $d['end_date']);
        }

        $lines[] = $footer;

        return '<pre>' . implode("\n", $lines) . '</pre>';
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderAudioPlaylist(array $d): string
    {
        return $this->renderLinkCard(
            'https://vk.ru/music/playlist/' . ($d['owner_id'] ?? 0) . '_' . ($d['id'] ?? 0),
            'Playlist: ' . ($d['title'] ?? '') . ' (' . ($d['count'] ?? 0) . ' tracks)'
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderVideoPlaylist(array $d): string
    {
        return $this->renderLinkCard(
            'https://vk.ru/video/playlist/' . ($d['owner_id'] ?? 0) . '_' . ($d['id'] ?? 0),
            'Video playlist: ' . ($d['title'] ?? '') . ' (' . ($d['count'] ?? 0) . ')',
            $this->getLargestImageUrl($d['photo'] ?? [])
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderPodcast(array $d): string
    {
        $title = $d['podcast_title'] ?? $d['title'] ?? 'Podcast';
        $artist = $d['artist'] ?? '';
        $url = $d['url'] ?? '#';
        $display = $artist !== '' ? "Podcast: {$title} - {$artist}" : "Podcast: {$title}";
        $cover = '';

        foreach ($d['podcast_cover'] ?? [] as $img) {
            if (isset($img['url']) === true) {
                $cover = $img['url'];
                break;
            }
        }

        $html = '';
        if ($cover !== '') {
            $html .= "<p>{$this->linkHtml($url, $this->image($cover, $title))}</p>";
        }
        $html .= "<p>{$this->link($url, $display)}</p>";

        if (($d['podcast_description'] ?? '') !== '') {
            $html .= '<p><small>' . $this->e(mb_substr($d['podcast_description'], 0, self::MAX_PREVIEW_LENGTH)) . '</small></p>';
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderEvent(array $d): string
    {
        $time = $d['time'] ?? 0;
        $date = $d['date'] ?? 0;
        $timeStr = $time > 0 ? date('Y-m-d H:i', $time) : ($date > 0 ? date('Y-m-d', $date) : '');
        $html = '<p>Event: ' . $this->e($d['text'] ?? 'Event');
        if ($timeStr !== '') {
            $html .= "<br><small>{$this->e($timeStr)}</small>";
        }
        if (($d['address'] ?? '') !== '') {
            $html .= '<br><small>Location: ' . $this->e($d['address']) . '</small>';
        }
        return $html . '</p>';
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderGraffiti(array $d): string
    {
        $url = $d['photo_586'] ?? $d['photo_200'] ?? '';
        return $url !== '' ? "<p>{$this->image($url, 'Graffiti')}</p>" : '';
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderGroup(array $d): string
    {
        $img = $d['photo_200'] ?? $d['photo_100'] ?? $d['photo_50'] ?? '';
        return $this->renderLinkCard(
            ($d['screen_name'] ?? '') !== '' ? 'https://vk.ru/' . $d['screen_name'] : '#',
            $d['name'] ?? 'Group',
            $img
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderDonutLink(array $d): string
    {
        return $this->renderLinkCard($d['url'] ?? '#', $d['text'] ?? 'VK Donut');
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderTextBroadcast(array $d): string
    {
        $preview = mb_substr($d['text'] ?? '', 0, self::MAX_PREVIEW_LENGTH);
        $extra = $preview !== '' ? "<p><small>{$this->e($preview)}</small></p>" : '';
        return $this->renderLinkCard($d['url'] ?? '#', $d['title'] ?? 'Text broadcast', '', $extra);
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderSituationalTheme(array $d): string
    {
        return $this->renderLinkCard($d['url'] ?? '#', $d['title'] ?? '');
    }

    /**
     * @param array<string, mixed> $d
     */
    private function renderSticker(array $d): string
    {
        $images = $d['images'] ?? [];
        if ($images === []) {
            return '';
        }
        usort($images, static fn(array $a, array $b): int => ($b['width'] ?? 0) <=> ($a['width'] ?? 0));
        $url = $images[0]['url'] ?? '';
        return $url !== '' ? "<p>{$this->image($url, 'Sticker')}</p>" : '';
    }

    /**
     * @param list<array<string, mixed>> $posts
     */
    private function processArticlesFromPosts(array $posts, int $ownerId, string $groupName): void
    {
        /** @var array<string, array{url: string, timestamp: int, author: string}> $articles */
        $articles = [];
        $ownerPattern = $this->articleOwnerPattern($ownerId, $groupName);

        foreach ($posts as $post) {
            $displayPost = $this->isRepost($post) === true ? $post['copy_history'][0] : $post;
            if (is_array($displayPost) === false) {
                continue;
            }

            $postTimestamp = (int) ($displayPost['date'] ?? time());
            $fromId = (int) ($displayPost['from_id'] ?? $displayPost['owner_id'] ?? 0);
            $postAuthor = $fromId !== 0 ? ($this->ownerNames[$fromId] ?? 'Unknown') : '';

            $this->extractArticlesFromPost($displayPost, $postTimestamp, $postAuthor, $ownerPattern, $articles);

            foreach ($post['copy_history'] ?? [] as $repost) {
                if (is_array($repost) === false) {
                    continue;
                }
                $this->extractArticlesFromPost($repost, $postTimestamp, $postAuthor, $ownerPattern, $articles);
            }
        }

        foreach ($articles as $a) {
            $article = $this->parseArticle($a['url'], $a['timestamp'], $a['author']);
            if ($article !== null) {
                $this->items[] = $article;
            }
        }
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, array{url: string, timestamp: int, author: string}> $articles
     * @param-out array<string, array{url: string, timestamp: int, author: string}> $articles
     */
    private function extractArticlesFromPost(array $post, int $defaultTimestamp, string $defaultAuthor, string $ownerPattern, array &$articles): void
    {
        $postTimestamp = (int) ($post['date'] ?? $defaultTimestamp);
        $fromId = (int) ($post['from_id'] ?? $post['owner_id'] ?? 0);
        $postAuthor = $fromId !== 0 ? ($this->ownerNames[$fromId] ?? $defaultAuthor) : $defaultAuthor;

        foreach ($this->findArticleLinks((string) ($post['text'] ?? ''), $ownerPattern) as $url) {
            $this->addArticle($articles, $url, $postTimestamp, $postAuthor, $ownerPattern);
        }

        foreach ($post['attachments'] ?? [] as $attachment) {
            if (is_array($attachment) === false) {
                continue;
            }
            $type = $attachment['type'] ?? '';

            if ($type === 'article') {
                $this->addArticle($articles, (string) ($attachment['article']['view_url'] ?? ''), $postTimestamp, $postAuthor, $ownerPattern);
            }

            if ($type === 'link') {
                $this->addArticle($articles, (string) ($attachment['link']['url'] ?? ''), $postTimestamp, $postAuthor, $ownerPattern);
            }
        }
    }

    /**
     * @param array<string, array{url: string, timestamp: int, author: string}> $articles
     * @param-out array<string, array{url: string, timestamp: int, author: string}> $articles
     */
    private function addArticle(array &$articles, string $url, int $timestamp, string $author, string $ownerPattern): void
    {
        if ($url === '' || $this->isArticleUrl($url, $ownerPattern) === false) {
            return;
        }
        $norm = $this->normalizeArticleUrl($url);
        if (isset($articles[$norm]) === false) {
            $articles[$norm] = [
                'url' => $url,
                'timestamp' => $timestamp,
                'author' => $author,
            ];
        }
    }

    /**
     * @return list<string>
     */
    private function findArticleLinks(string $text, string $ownerPattern): array
    {
        $pattern = '~(?:https?://)?(?:www\.|m\.)?vk\.(?:ru|com)/@' . $ownerPattern . '-[^\s<\[\]|]*~iu';
        if (preg_match_all($pattern, $text, $matches) === false) {
            return [];
        }

        $urls = [];
        foreach ($matches[0] as $match) {
            if (preg_match('~^https?://~i', $match) === 0) {
                $match = 'https://' . $match;
            }
            $cleanUrl = $this->normalizeArticleUrl($match);
            if ($cleanUrl !== '' && $this->isArticleUrl($cleanUrl, $ownerPattern) === true) {
                $urls[] = $cleanUrl;
            }
        }

        return array_values(array_unique($urls));
    }

    private function isArticleUrl(string $url, string $ownerPattern): bool
    {
        if ($url === '') {
            return false;
        }

        $pattern = '~https?://(?:www\.|m\.)?vk\.(?:ru|com)/@' . $ownerPattern . '-~iu';

        return preg_match($pattern, $url) === 1;
    }

    private function articleOwnerPattern(int $ownerId, string $groupName): string
    {
        $slugs = [];
        $name = strtolower(trim($groupName));
        if ($name !== '') {
            $slugs[] = $name;
        }

        if ($ownerId < 0) {
            $groupId = -$ownerId;
            $slugs[] = '-' . $groupId;
            $slugs[] = 'club' . $groupId;
            $slugs[] = 'public' . $groupId;
        } else {
            $slugs[] = 'id' . $ownerId;
        }

        $quoted = array_map(
            static fn(string $slug): string => preg_quote($slug, '~'),
            array_values(array_unique($slugs))
        );

        return '(?:' . implode('|', $quoted) . ')';
    }

    private function normalizeArticleUrl(string $url): string
    {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['scheme'], $parsed['host'], $parsed['path']) === false) {
            return $url;
        }

        $host = strtolower($parsed['host']);
        $host = preg_replace('/^(?:www\.|m\.)/', '', $host) ?? $host;
        if ($host === 'vk.com') {
            $host = 'vk.ru';
        }

        return strtolower($parsed['scheme']) . '://' . $host . $parsed['path'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseArticle(string $url, int $parentTimestamp, string $parentAuthor): ?array
    {
        $normalized = $this->normalizeArticleUrl($url);
        $cacheKey = 'vk2_article_' . md5($normalized);
        $cached = $this->loadCacheValue($cacheKey);

        if (is_array($cached) === true) {
            $cached['timestamp'] = $parentTimestamp;
            $cached['author'] = $parentAuthor;
            return $cached;
        }

        try {
            $html = getContents($url);
        } catch (\Exception $e) {
            $this->logger?->warning('Failed to fetch VK article', ['e' => $e, 'url' => $url]);
            return null;
        }

        if ($html === '') {
            return null;
        }

        $dom = parseHtmlDocument($html);

        $articleBlock = $dom->querySelector('[id^="article_view_"]');
        $articleBlock ??= $dom->querySelector('.article_content');
        $articleBlock ??= $dom->querySelector('.article__content');
        $articleBlock ??= $dom->querySelector('[class*="article"]');
        $articleBlock ??= $dom->querySelector('article');
        if ($articleBlock === null) {
            return null;
        }

        $title = $this->extractArticleTitle($dom);
        $content = $this->cleanArticleContent($articleBlock);

        if (trim(strip_tags($content)) === '') {
            return null;
        }

        $article = [
            'title' => $title,
            'uri' => $normalized,
            'content' => $content,
            'timestamp' => $parentTimestamp,
            'author' => $parentAuthor,
            'uid' => 'vk:article:' . $normalized,
            'categories' => ['article'],
        ];

        $this->saveCacheValue($cacheKey, $article, self::CACHE_TIMEOUT);

        return $article;
    }

    private function extractArticleTitle(\Dom\HTMLDocument $dom): string
    {
        $selectors = [
            '.article_title',
            'h1.article__title',
            '.article__title',
        ];

        foreach ($selectors as $selector) {
            $element = $dom->querySelector($selector);
            if ($element === null) {
                continue;
            }
            $title = trim((string) $element->textContent);
            if ($title !== '') {
                return $title;
            }
        }

        $ogTitle = $dom->querySelector('meta[property="og:title"]');
        if ($ogTitle !== null) {
            $content = $ogTitle->getAttribute('content');
            if ($content !== null && trim($content) !== '') {
                return trim($content);
            }
        }

        $titleTag = $dom->querySelector('title');
        if ($titleTag !== null) {
            $text = trim((string) $titleTag->textContent);
            if ($text !== '') {
                return $text;
            }
        }

        return 'Article';
    }

    private function cleanArticleContent(\Dom\Element $articleBlock): string
    {
        $this->removeJunkElements($articleBlock);
        $this->processFigures($articleBlock);
        $this->processImages($articleBlock);
        $this->processLists($articleBlock);

        $content = $articleBlock->innerHTML ?? '';
        $content = break_annoying_html_tags($content);

        return trim($content);
    }

    private function removeJunkElements(\Dom\Element $articleBlock): void
    {
        foreach ($articleBlock->querySelectorAll('.article__info_line, h1, script, style, noscript, iframe') as $el) {
            $el->remove();
        }
    }

    private function processFigures(\Dom\Element $articleBlock): void
    {
        foreach ($articleBlock->querySelectorAll('figure') as $figure) {
            if ($figure->parentElement === null) {
                continue;
            }

            $this->extractImageFromFigure($figure);
            $this->extractCaptionFromFigure($figure);

            $figure->remove();
        }
    }

    private function extractImageFromFigure(\Dom\Element $figure): void
    {
        $img = $figure->querySelector('img');
        if ($img === null) {
            return;
        }

        $bestUrl = $this->getBestImageFromFigure($figure, $img);
        if ($bestUrl === null) {
            return;
        }

        $ownerDoc = $figure->ownerDocument;
        if ($ownerDoc === null) {
            return;
        }

        $newImg = $ownerDoc->createElement('img');
        $newImg->setAttribute('src', $this->fixVkArticleImageUrl($bestUrl));
        $alt = $img->getAttribute('alt');
        if ($alt !== null) {
            $newImg->setAttribute('alt', $alt);
        }
        $newImg->setAttribute('style', 'display: block; max-width: 1400px; width: auto; height: auto;');
        $figure->before($newImg);
    }

    private function getBestImageFromFigure(\Dom\Element $figure, \Dom\Element $img): ?string
    {
        $sizesJson = null;
        $sizerWrap = $figure->querySelector('.article_object_sizer_wrap');
        if ($sizerWrap !== null) {
            $sizesAttr = $sizerWrap->getAttribute('data-sizes');
            if ($sizesAttr !== null && $sizesAttr !== '') {
                $decoded = html_entity_decode($sizesAttr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                try {
                    $parsed = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $parsed = null;
                }
                if (is_array($parsed) === true) {
                    $sizesJson = $parsed;
                }
            }
        }

        if (is_array($sizesJson) === true) {
            $maxWidth = 0;
            $bestUrl = null;
            foreach ($sizesJson as $sizeData) {
                if (is_array($sizeData) === true && isset($sizeData[0], $sizeData[1]) === true) {
                    $url = $sizeData[0];
                    $width = (int) $sizeData[1];
                    if ($width > $maxWidth) {
                        $maxWidth = $width;
                        $bestUrl = $url;
                    }
                }
            }
            if ($bestUrl !== null) {
                return $bestUrl;
            }
        }

        return $this->pickImageSrc(
            $img->getAttribute('data-full'),
            $img->getAttribute('data-original'),
            $img->getAttribute('data-src'),
            $img->getAttribute('src')
        );
    }

    private function extractCaptionFromFigure(\Dom\Element $figure): void
    {
        $caption = $figure->querySelector('figcaption');
        if ($caption === null) {
            return;
        }

        $captionText = '';
        $captionsJson = $caption->getAttribute('data-captions');
        if ($captionsJson !== null && $captionsJson !== '') {
            $decoded = html_entity_decode($captionsJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            try {
                $parsed = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $parsed = null;
            }
            if (is_array($parsed) === true && isset($parsed[0]) === true && $parsed[0] !== '') {
                $captionText = $parsed[0];
            }
        }
        if ($captionText === '') {
            $captionText = trim($caption->textContent ?? '');
        }

        if ($captionText === '') {
            return;
        }

        $ownerDoc = $figure->ownerDocument;
        if ($ownerDoc === null) {
            return;
        }

        $wrapper = $ownerDoc->createElement('p');
        $wrapper->textContent = $captionText;
        $wrapper->setAttribute('style', 'font-style: italic; font-size: 0.9em; color: #666; text-align: center;');
        $figure->before($wrapper);
    }

    private function processImages(\Dom\Element $articleBlock): void
    {
        foreach ($articleBlock->querySelectorAll('img') as $img) {
            $bestSrc = $this->getBestImageSrc($img);
            if ($bestSrc !== null) {
                $img->setAttribute('src', $this->fixVkArticleImageUrl($bestSrc));
            }

            $srcset = $img->getAttribute('srcset');
            if ($srcset !== null && $srcset !== '') {
                $img->setAttribute('srcset', $this->fixVkSrcset($srcset));
            }

            $img->removeAttribute('onerror');
            $img->removeAttribute('onload');
            $img->removeAttribute('loading');
            $img->removeAttribute('width');
            $img->removeAttribute('height');
            $img->setAttribute('style', 'display: block; max-width: 1400px; width: auto; height: auto;');
        }
    }

    private function getBestImageSrc(\Dom\Element $img): ?string
    {
        return $this->pickImageSrc(
            $img->getAttribute('data-full'),
            $img->getAttribute('data-original'),
            $img->getAttribute('data-src'),
            $img->getAttribute('src')
        );
    }

    private function pickImageSrc(?string ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== '' && preg_match('/^(?:data:|javascript:)/i', $candidate) === 0) {
                return $candidate;
            }
        }

        return null;
    }

    private function processLists(\Dom\Element $articleBlock): void
    {
        foreach ($articleBlock->querySelectorAll('ol, ul') as $list) {
            $list->removeAttribute('class');

            $isOrdered = $list->localName === 'ol';
            $startAttr = $list->getAttribute('start');

            $style = 'display: block !important; margin: 1em 0 !important; padding-left: 2em !important; ';
            if ($isOrdered === true) {
                $style .= 'list-style: decimal outside !important; ';
            } else {
                $style .= 'list-style: disc outside !important; ';
            }

            if ($isOrdered === true && $startAttr !== null && $startAttr !== '') {
                $start = (int) $startAttr;
                if ($start > 1) {
                    $style .= 'counter-reset: item ' . ($start - 1) . ' !important; ';
                }
            }

            $list->setAttribute('style', $style);
        }

        foreach ($articleBlock->querySelectorAll('ol > li, ul > li') as $li) {
            $li->removeAttribute('class');

            $parentList = $li->parentElement;
            $isOrdered = $parentList !== null && $parentList->localName === 'ol';

            $style = 'display: list-item !important; margin: 0.5em 0 !important; ';

            if ($isOrdered === true) {
                $style .= 'list-style-type: decimal !important; ';
            } else {
                $style .= 'list-style-type: disc !important; ';
            }

            $li->setAttribute('style', $style);
        }
    }

    private function fixVkArticleImageUrl(string $url): string
    {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $url = trim($url);

        if ($url === '') {
            return '';
        }

        if (preg_match('/^(javascript|data|vbscript):/i', $url) === 1) {
            return '';
        }

        if (preg_match('~^https?://~i', $url) === 0) {
            if (str_starts_with($url, '//') === true) {
                $url = 'https:' . $url;
            } else {
                return '';
            }
        }

        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['query']) === false) {
            return $url;
        }

        parse_str($parsed['query'], $queryParams);
        $asRaw = $queryParams['as'] ?? '';
        $as = is_string($asRaw) === true ? $asRaw : '';

        if ($as !== '') {
            $sizes = explode(',', $as);
            $maxWidth = 0;
            foreach ($sizes as $size) {
                $parts = explode('x', $size);
                if (isset($parts[0]) === true) {
                    $w = (int) $parts[0];
                    if ($w > $maxWidth) {
                        $maxWidth = $w;
                    }
                }
            }

            if ($maxWidth > 0) {
                $replaced = preg_replace(
                    '/([?&])cs=[^&]+/',
                    '$1cs=' . $maxWidth . 'x0',
                    $url
                );
                if ($replaced !== null) {
                    $url = $replaced;
                }
            }
        }

        return $url;
    }

    private function fixVkSrcset(string $srcset): string
    {
        $parts = explode(',', $srcset);
        $result = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $spacePos = strpos($part, ' ');
            if ($spacePos === false) {
                $result[] = $part;
                continue;
            }

            $url = substr($part, 0, $spacePos);
            $descriptor = substr($part, $spacePos);
            $result[] = $this->fixVkArticleImageUrl($url) . $descriptor;
        }

        return implode(', ', $result);
    }

    private function renderLinkCard(string $url, string $title, string $img = '', string $extra = ''): string
    {
        $eTitle = $this->e($title);
        $inner = $img !== '' ? $this->image($img, $title) . "<br>{$eTitle}" : $eTitle;
        $html = "<p>{$this->linkHtml($url, $inner)}</p>";
        return $extra !== '' ? $html . $extra : $html;
    }

    private function e(?string $value): string
    {
        return e($value ?? '');
    }

    private function safeLink(string $url, string $text = ''): string
    {
        $url = trim($url);
        if ($url === '' || is_safe_uri($url) === false) {
            return $this->e($text !== '' ? $text : $url);
        }
        return $this->linkHtml($url, $this->e($text !== '' ? $text : $url));
    }

    private function link(string $url, string $text): string
    {
        return $this->linkHtml($url, $this->e($text));
    }

    private function linkHtml(string $url, string $html): string
    {
        return "<a href='{$this->e($url)}' target='_blank' rel='noopener noreferrer'>{$html}</a>";
    }

    private function image(string $url, string $alt): string
    {
        return "<img src='{$this->e($url)}' alt='{$this->e($alt)}' style='display: block; max-width: 1400px; width: auto; height: auto;'>";
    }
}
