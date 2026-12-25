<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

/**
 * Port of the RSSHub Twitch routes (Live, Channel Video, Stream Schedule) by hoilc.
 * Uses the public Twitch web-player GraphQL client ID, the same one streamlink uses.
 */
final class TwitchBridge extends BridgeAbstract
{
    public const NAME = 'Twitch';
    public const URI = 'https://www.twitch.tv/';
    public const DESCRIPTION = 'Live streams, channel videos and stream schedule for a Twitch channel';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 300;

    private const string GQL_URI = 'https://gql.twitch.tv/gql';

    // Public web-player client ID, shared with streamlink:
    // https://github.com/streamlink/streamlink/blob/master/src/streamlink/plugins/twitch.py
    private const string CLIENT_ID = 'kimne78kx3ncx6brgo4mv6wki5h1ko';

    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string EMBED_MAX_SIZE = '2m';
    private const int IMAGE_CACHE_TTL = 604800;

    // Twitch purple left bar, same technique as NginxBase headings.
    private const array CSS = [
        'schedule' => 'border-left:4px solid #9147ff; padding-left:12px; margin:8px 0; line-height:1.5;',
    ];

    private const string SCHEDULE_QUERY = <<<'GRAPHQL'
        query StreamSchedule($login: String!, $startAt: Time!, $endAt: Time!, $startingWeekday: String, $utcOffsetMinutes: Int) {
            currentUser { id login }
            user(login: $login) {
                id
                primaryColorHex
                lastBroadcast { id startedAt }
                broadcastSettings { id title }
                stream {
                    id createdAt viewersCount
                    previewImageURL(width: 320, height: 180)
                    verticalPreviewImageURL: previewImageURL(height: 320, width: 180)
                    height width isDualFormat
                    game { id slug name }
                }
                videos(first: 30, type: ARCHIVE, sort: TIME, options: { searchRangeStartAt: $startAt, searchRangeEndAt: $endAt }) {
                    edges { node { id title createdAt lengthSeconds viewCount previewThumbnailURL(width: 320, height: 180) game { id slug name } } }
                }
                channel {
                    id
                    schedule {
                        id
                        nextSegment { id startAt }
                        interruption { startAt endAt reason }
                        segments(startingWeekday: $startingWeekday, utcOffsetMinutes: $utcOffsetMinutes, relativeDate: $startAt) {
                            id baseSegmentID title startAt endAt isCancelled cancelledUntil hasReminder repeatEndsAfterCount
                            categories { id slug name boxArtURL(width: 144, height: 192) }
                        }
                    }
                }
            }
        }
    GRAPHQL;

    public const PARAMETERS = [
        'Live' => [
            'login' => [
                'name' => 'Channel login',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'lofigirl',
                'title' => 'Twitch username, the part after twitch.tv/',
                'pattern' => '[A-Za-z0-9_]+',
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
                'title' => 'Download the live preview and embed it as a data URI, so readers need no direct access to the Twitch CDN. Auto enables this whenever a proxy profile is selected',
            ],
        ],
        'Channel Videos' => [
            'login' => [
                'name' => 'Channel login',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'strogo',
                'title' => 'Twitch username, the part after twitch.tv/',
                'pattern' => '[A-Za-z0-9_]+',
            ],
            'filter' => [
                'name' => 'Video type',
                'type' => 'list',
                'values' => [
                    'All' => 'all',
                    'Archive (past broadcasts)' => 'archive',
                    'Highlights' => 'highlights',
                ],
                'defaultValue' => 'all',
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
                'title' => 'Download video previews and embed them as data URIs, so readers need no direct access to the Twitch CDN. Auto enables this whenever a proxy profile is selected',
            ],
        ],
        'Stream Schedule' => [
            'login' => [
                'name' => 'Channel login',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'strogo',
                'title' => 'Twitch username, the part after twitch.tv/',
                'pattern' => '[A-Za-z0-9_]+',
            ],
        ],
        'global' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for the GraphQL request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    private string $login = '';
    private string $displayName = '';
    private string $shelfTitle = '';
    private string $profileImageURL = '';
    private string $channelDescription = '';

    public function collectData(): void
    {
        $login = strtolower(trim((string) $this->getInput('login')));
        if ($login === '') {
            throwClientException('A channel login is required');
        }
        $this->login = $login;

        if ($this->queriedContext === 'Live') {
            $this->collectLive($login);
        } elseif ($this->queriedContext === 'Channel Videos') {
            $this->collectVideos($login);
        } elseif ($this->queriedContext === 'Stream Schedule') {
            $this->collectSchedule($login);
        } else {
            throwClientException('Unknown context');
        }
    }

    public function getName(): string
    {
        $name = $this->displayName;
        if ($name === '') {
            $login = $this->getInput('login');
            $name = is_string($login) === true ? strtolower(trim($login)) : '';
        }
        if ($name === '') {
            return self::NAME;
        }
        return match ($this->queriedContext) {
            'Live' => 'Twitch - ' . $name . ' - Live',
            'Channel Videos' => 'Twitch - ' . $name . ' - ' . ($this->shelfTitle !== '' ? $this->shelfTitle : 'Videos'),
            'Stream Schedule' => 'Twitch - ' . $name . ' - Schedule',
            default => self::NAME,
        };
    }

    public function getURI(): string
    {
        return $this->login !== '' ? 'https://www.twitch.tv/' . $this->login : self::URI;
    }

    public function getIcon(): string
    {
        return $this->profileImageURL !== '' ? $this->profileImageURL : parent::getIcon();
    }

    public function getDescription(): string
    {
        return $this->channelDescription !== '' ? $this->channelDescription : parent::getDescription();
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

    private function embedImage(string $url, int $cacheTtl): string
    {
        $profile = $this->getProfile();

        return media_embed_url_to_data_uri(
            $url,
            $this->cache,
            $cacheTtl,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    private function collectLive(string $login): void
    {
        $result = $this->gqlQuery([
            self::persisted('ChannelShell', 'fea4573a7bf2644f5b3f2cbbdcbee0d17312e48d2e55f080589d053aad353f11', [
                'login' => $login,
                'lcpVideosEnabled' => false,
            ]),
            self::persisted('StreamMetadata', 'b57f9b910f8cd1a4659d894fe7550ccc81ec9052c01e438b290fd66a040b9b93', [
                'channelLogin' => $login,
                'includeIsDJ' => true,
            ]),
            self::persisted('RealtimeStreamTagList', 'a4747cac9d8e8bf6cf80969f6da6363ca1bdbd80fe136797e71504eb404313fd', [
                'channelLogin' => $login,
            ]),
            self::persisted('ChannelRoot_AboutPanel', '0df42c4d26990ec1216d0b815c92cc4a4a806e25b352b66ac1dd91d5a1d59b80', [
                'channelLogin' => $login,
                'skipSchedule' => true,
                'includeIsDJ' => true,
            ]),
        ]);

        $shell = self::arr(self::arr($result[0] ?? null)['data'] ?? null);
        $userOrError = self::arr($shell['userOrError'] ?? null);
        if (self::str($userOrError['id'] ?? null) === '') {
            $typename = self::str($userOrError['__typename'] ?? null);
            throwClientException($typename !== '' ? 'Twitch user error: ' . $typename : 'Username does not exist');
        }

        $displayName = self::str($userOrError['displayName'] ?? null);
        $displayName = $displayName !== '' ? $displayName : $login;
        $this->displayName = $displayName;

        $aboutUser = self::arr(self::arr(self::arr($result[3] ?? null)['data'] ?? null)['user'] ?? null);
        $this->profileImageURL = self::str($aboutUser['profileImageURL'] ?? null);
        $this->channelDescription = self::str($aboutUser['description'] ?? null);

        $metadataUser = self::arr(self::arr(self::arr($result[1] ?? null)['data'] ?? null)['user'] ?? null);
        $stream = self::arr($metadataUser['stream'] ?? null);
        if ($stream === []) {
            // Offline: an empty feed is a valid result (RSSHub allowEmpty).
            return;
        }

        $streamId = self::str($stream['id'] ?? null);
        $createdAt = self::str($stream['createdAt'] ?? null);
        $timestamp = $createdAt !== '' ? strtotime($createdAt) : false;
        $title = self::str(self::arr($metadataUser['lastBroadcast'] ?? null)['title'] ?? null);

        $tagsData = self::arr(self::arr($result[2] ?? null)['data'] ?? null);
        $tagsStream = self::arr(self::arr($tagsData['user'] ?? null)['stream'] ?? null);
        $categories = self::names(self::arr($tagsStream['freeformTags'] ?? null));

        $previewUrl = 'https://static-cdn.jtvnw.net/previews-ttv/live_user_' . $login . '.jpg';
        // Live preview is a rolling snapshot at a fixed URL: keep its embed cache short.
        $preview = $this->shouldEmbedImages() === true ? $this->embedImage($previewUrl, self::CACHE_TIMEOUT) : $previewUrl;

        $item = [
            'title' => $title !== '' ? $title : $displayName . ' is live',
            'uri' => $this->getURI(),
            'content' => '<img style="max-width: 100%;" src="' . e($preview) . '">',
            'author' => $displayName,
            'uid' => $streamId !== '' ? $streamId : $login . '-live-' . $createdAt,
            'categories' => $categories,
        ];
        if ($timestamp !== false) {
            $item['timestamp'] = $timestamp;
        }
        $this->items[] = $item;
    }

    private function collectVideos(string $login): void
    {
        $filter = strtolower((string) $this->getInput('filter'));
        $shelfType = match ($filter) {
            'archive' => 'LATEST_BROADCASTS',
            'highlights' => 'LATEST_NON_BROADCASTS',
            'all' => 'ALL_VIDEOS',
            default => throwClientException('Unsupported filter type "' . $filter . '"'),
        };

        $result = $this->gqlQuery([
            self::persisted('ChannelVideoShelvesQuery', '7b31d8ae7274b79d169a504e3727baaaed0d5ede101f4a38fc44f34d76827903', [
                'channelLogin' => $login,
                'first' => 5,
            ]),
        ]);

        $user = self::arr(self::arr(self::arr($result[0] ?? null)['data'] ?? null)['user'] ?? null);
        if (self::str($user['id'] ?? null) === '') {
            throwClientException('Username does not exist');
        }

        $displayName = self::str($user['displayName'] ?? null);
        $displayName = $displayName !== '' ? $displayName : $login;
        $this->displayName = $displayName;

        $shelf = null;
        foreach (self::arr(self::arr($user['videoShelves'] ?? null)['edges'] ?? null) as $edge) {
            $node = self::arr(self::arr($edge)['node'] ?? null);
            if (self::str($node['type'] ?? null) === $shelfType) {
                $shelf = $node;
                break;
            }
        }
        if ($shelf === null) {
            throwClientException('No videos found for filter "' . $filter . '"');
        }

        $this->shelfTitle = self::str($shelf['title'] ?? null);
        $embed = $this->shouldEmbedImages();

        foreach (self::arr($shelf['items'] ?? null) as $video) {
            $video = self::arr($video);
            $videoId = self::str($video['id'] ?? null);
            if ($videoId === '') {
                continue;
            }

            $title = self::str($video['title'] ?? null);
            $publishedAt = self::str($video['publishedAt'] ?? null);
            $timestamp = $publishedAt !== '' ? strtotime($publishedAt) : false;

            $content = '';
            $thumbnail = self::str($video['previewThumbnailURL'] ?? null);
            if ($thumbnail !== '') {
                $image = $embed === true ? $this->embedImage($thumbnail, self::IMAGE_CACHE_TTL) : $thumbnail;
                $content .= '<img style="max-width: 100%;" src="' . e($image) . '">';
            }
            $animated = self::str($video['animatedPreviewURL'] ?? null);
            if ($animated !== '') {
                $image = $embed === true ? $this->embedImage($animated, self::IMAGE_CACHE_TTL) : $animated;
                $content .= ($content !== '' ? '<br/>' : '') . '<img style="max-width: 100%;" src="' . e($image) . '">';
            }

            $game = self::str(self::arr($video['game'] ?? null)['displayName'] ?? null);

            $item = [
                'title' => $title !== '' ? $title : 'Video ' . $videoId,
                'uri' => 'https://www.twitch.tv/videos/' . $videoId,
                'content' => $content,
                'author' => $displayName,
                'uid' => $videoId,
            ];
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }
            if ($game !== '') {
                $item['categories'] = [$game];
            }
            $this->items[] = $item;
        }
    }

    private function collectSchedule(string $login): void
    {
        // Anchor the window to the start of the current UTC day so the POST body
        // (and thus the upstream HTTP cache key) stays stable between regenerations;
        // the returned schedule week is the same for any instant within that day.
        $startAt = gmdate('Y-m-d\T00:00:00\Z');
        $endAt = gmdate('Y-m-d\T00:00:00\Z', time() + 7 * 86400);

        $result = $this->gqlQuery([
            self::persisted('ChannelShell', 'c3ea5a669ec074a58df5c11ce3c27093fa38534c94286dc14b68a25d5adcbf55', [
                'login' => $login,
                'lcpVideosEnabled' => false,
            ]),
            [
                'operationName' => 'StreamSchedule',
                'variables' => [
                    'login' => $login,
                    'startingWeekday' => 'MONDAY',
                    'utcOffsetMinutes' => 480,
                    'startAt' => $startAt,
                    'endAt' => $endAt,
                ],
                'query' => self::SCHEDULE_QUERY,
            ],
        ]);

        $scheduleUser = self::arr(self::arr(self::arr($result[1] ?? null)['data'] ?? null)['user'] ?? null);
        if (self::str($scheduleUser['id'] ?? null) === '') {
            throwClientException('Username does not exist');
        }

        $shell = self::arr(self::arr($result[0] ?? null)['data'] ?? null);
        $displayName = self::str(self::arr($shell['userOrError'] ?? null)['displayName'] ?? null);
        $displayName = $displayName !== '' ? $displayName : $login;
        $this->displayName = $displayName;

        $schedule = self::arr(self::arr($scheduleUser['channel'] ?? null)['schedule'] ?? null);
        foreach (self::arr($schedule['segments'] ?? null) as $segment) {
            $segment = self::arr($segment);
            $start = self::str($segment['startAt'] ?? null);
            $timestamp = $start !== '' ? strtotime($start) : false;
            if ($timestamp === false) {
                continue;
            }

            $segmentId = self::str($segment['id'] ?? null);
            $title = self::str($segment['title'] ?? null);
            $end = self::str($segment['endAt'] ?? null);

            $line = $this->scheduleTimeRange($timestamp, $end);
            $content = $line !== '' ? '<div style="' . self::CSS['schedule'] . '">' . e($line) . '</div>' : '';

            $this->items[] = [
                'title' => $title !== '' ? $title : 'Scheduled stream',
                'uri' => $this->getURI(),
                'content' => $content,
                'timestamp' => $timestamp,
                'author' => $displayName,
                'uid' => $segmentId !== '' ? $segmentId : $login . '-segment-' . $start,
                'categories' => self::names(self::arr($segment['categories'] ?? null)),
            ];
        }
    }

    /**
     * Renders "Tuesday, December 22, 2026 · 21:00 — 03:00" in the instance TZ.
     * DateTimeImmutable::format() always emits English names, so no locale is needed.
     */
    private function scheduleTimeRange(int $startTimestamp, string $endAt): string
    {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $start = (new \DateTimeImmutable('@' . $startTimestamp))->setTimezone($timezone);

        $line = $start->format('l, F j, Y') . ' · ' . $start->format('H:i');

        $endTimestamp = $endAt !== '' ? strtotime($endAt) : false;
        if ($endTimestamp !== false) {
            $end = (new \DateTimeImmutable('@' . $endTimestamp))->setTimezone($timezone);
            $line .= ' — ' . $end->format('H:i');
        }

        return $line;
    }

    /**
     * Sends a batch of GraphQL operations to the Twitch GQL endpoint.
     *
     * @param list<array<string, mixed>> $operations
     * @return list<mixed>
     */
    private function gqlQuery(array $operations): array
    {
        try {
            $body = Json::encode($operations, false);
        } catch (\JsonException $e) {
            throwServerException('Failed to encode Twitch GQL request: ' . $e->getMessage());
        }

        $headers = [
            'Client-ID' => self::CLIENT_ID,
            'Referer' => 'https://player.twitch.tv',
            'Content-Type' => 'application/json',
        ];

        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            $raw = getContents(self::GQL_URI, $headers, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
            ]);
        } else {
            $raw = getProtectedContents(self::GQL_URI, $profile, [
                'headers' => $headers,
                'post_data' => $body,
                'timeout' => self::PROXY_TIMEOUT_MS,
                'cache_ttl' => self::CACHE_TIMEOUT,
            ]);
        }

        try {
            $decoded = Json::decode($raw);
        } catch (\JsonException $e) {
            throwServerException('Twitch GQL returned invalid JSON: ' . $e->getMessage());
        }

        if (is_array($decoded) === false || $decoded === []) {
            throwServerException('Twitch GQL returned an empty response');
        }

        foreach ($decoded as $entry) {
            if (is_array($entry) === false) {
                throwServerException('Twitch GQL returned an unexpected response entry');
            }
            $errors = $entry['errors'] ?? null;
            if (is_array($errors) === true && $errors !== []) {
                $messages = [];
                foreach ($errors as $error) {
                    $message = self::str(self::arr($error)['message'] ?? null);
                    $messages[] = $message !== '' ? $message : 'unknown error';
                }
                throwServerException('Twitch GQL error: ' . implode('; ', $messages));
            }
            if (is_array($entry['data'] ?? null) === false) {
                throwServerException('Twitch GQL response is missing data');
            }
        }

        return array_values($decoded);
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private static function persisted(string $operationName, string $sha256Hash, array $variables): array
    {
        return [
            'operationName' => $operationName,
            'extensions' => [
                'persistedQuery' => [
                    'version' => 1,
                    'sha256Hash' => $sha256Hash,
                ],
            ],
            'variables' => $variables,
        ];
    }

    /**
     * @param array<array-key, mixed> $entries
     * @return list<string>
     */
    private static function names(array $entries): array
    {
        $names = [];
        foreach ($entries as $entry) {
            $name = self::str(self::arr($entry)['name'] ?? null);
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }

    private static function str(mixed $value): string
    {
        if (is_string($value) === true) {
            return $value;
        }
        return is_int($value) === true || is_float($value) === true ? (string) $value : '';
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }
}
