<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;

final class BlueskyBridge extends BridgeAbstract
{
    public const NAME = 'Bluesky';
    public const URI = 'https://bsky.app';
    public const DESCRIPTION = 'Fetches posts from Bluesky';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    public const PARAMETERS = [
        'Posts from a user' => [
            'user_id' => [
                'name' => 'User Handle or DID',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'did:plc:z72i7hdynmk6r22z27h6tvur',
                'title' => 'ATProto / Bsky.app handle or DID',
            ],
            'feed_filter' => [
                'name' => 'Feed type',
                'type' => 'list',
                'defaultValue' => 'posts_and_author_threads',
                'values' => [
                    'Authored posts / threads and reposts' => 'posts_and_author_threads',
                    'All posts, replies and reposts' => 'posts_with_replies',
                    'Root posts only' => 'posts_no_replies',
                    'Media only' => 'posts_with_media',
                ],
            ],
            'include_reposts' => [
                'name' => 'Include Reposts?',
                'type' => 'checkbox',
                'defaultValue' => 'checked',
            ],
            'include_reply_context' => [
                'name' => 'Include Reply context?',
                'type' => 'checkbox',
            ],
            'verbose_title' => [
                'name' => 'Use verbose feed item titles?',
                'type' => 'checkbox',
            ],
        ],
    ];

    /** @var array<string, mixed>|null */
    private ?array $profile = null;

    public function getName(): string
    {
        if ($this->profile !== null) {
            if (($this->profile['handle'] ?? '') === 'handle.invalid') {
                return sprintf('Bluesky - %s', $this->profile['displayName'] ?? '');
            }
            return sprintf('Bluesky - %s (@%s)', $this->profile['displayName'] ?? '', $this->profile['handle'] ?? '');
        }
        return parent::getName();
    }

    public function getURI(): string
    {
        if ($this->profile !== null) {
            if (($this->profile['handle'] ?? '') === 'handle.invalid') {
                return self::URI . '/profile/' . ($this->profile['did'] ?? '');
            }
            return self::URI . '/profile/' . ($this->profile['handle'] ?? '');
        }
        return parent::getURI();
    }

    public function getIcon(): string
    {
        if ($this->profile !== null && isset($this->profile['avatar']) === true) {
            return $this->profile['avatar'];
        }
        return parent::getIcon();
    }

    public function getDescription(): string
    {
        if ($this->profile !== null && isset($this->profile['description']) === true) {
            return $this->profile['description'];
        }
        return parent::getDescription();
    }

    /**
     * @param array<string, mixed> $external
     */
    private function parseExternal(array $external, string $did): string
    {
        $description = '';
        $externalUri = $external['uri'] ?? '';
        $externalTitle = e((string)($external['title'] ?? ''));
        $externalDescription = e((string)($external['description'] ?? ''));
        $thumb = $external['thumb'] ?? null;

        if (preg_match('/http(|s):\/\/media\.tenor\.com/', $externalUri) === 1) {
            $tenorInterstitial = str_replace('media.tenor.com', 'media1.tenor.com/m', $externalUri);
            $description .= "<figure><a href=\"{$tenorInterstitial}\"><img src=\"{$externalUri}\"/></a><figcaption>{$externalTitle}</figcaption></figure>";
        } else {
            $host = parse_url($externalUri)['host'] ?? '';
            $thumbDesc = '';
            if ($thumb !== null && isset($thumb['ref']['$link']) === true) {
                $thumbDesc = '<img src="https://cdn.bsky.app/img/feed_thumbnail/plain/' . $did . '/' . $thumb['ref']['$link'] . '@jpeg"/>';
            }
            $externalDescriptionTag = $externalDescription !== '' ? "<figcaption>({$host}) {$externalDescription}</figcaption>" : '';
            $description .= '<br><blockquote><b><a href="' . $externalUri . '">' . $externalTitle . '</a></b>';
            $description .= '<figure>' . $thumbDesc . $externalDescriptionTag . '</figure></blockquote>';
        }
        return $description;
    }

    /**
     * Render the post text with link facets applied.
     *
     * Facet indices are byte offsets into the RAW text, so the text is walked
     * segment by segment: plain spans are escaped, link spans are wrapped in
     * an anchor with an escaped href. This avoids the previous bugs where the
     * substring was taken from raw text but searched in escaped text (links
     * with &/<>' were lost), every occurrence was replaced, and the href/label
     * were injected unescaped.
     *
     * @param array<string, mixed> $record
     */
    private function textToDescription(array $record): string
    {
        if (isset($record['value']) === true && is_array($record['value']) === true) {
            $record = $record['value'];
        }
        $text = (string)($record['text'] ?? '');
        $len = strlen($text);

        $links = [];
        $facets = $record['facets'] ?? [];
        if (is_array($facets) === true) {
            foreach ($facets as $facet) {
                if (is_array($facet) === true && ($facet['features'][0]['$type'] ?? '') === 'app.bsky.richtext.facet#link') {
                    $start = (int)($facet['index']['byteStart'] ?? 0);
                    $end = (int)($facet['index']['byteEnd'] ?? 0);
                    if ($start >= 0 && $end > $start && $end <= $len) {
                        $links[] = [$start, $end, (string)($facet['features'][0]['uri'] ?? '')];
                    }
                }
            }
        }
        usort($links, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $out = '';
        $cursor = 0;
        foreach ($links as [$start, $end, $uri]) {
            if ($start < $cursor) {
                continue;
            }
            $out .= e(substr($text, $cursor, $start - $cursor));
            $out .= '<a href="' . e($uri) . '">' . e(substr($text, $start, $end - $start)) . '</a>';
            $cursor = $end;
        }
        $out .= e(substr($text, $cursor));

        return nl2br($out);
    }

    public function collectData(): void
    {
        $userId = (string)$this->getInput('user_id');
        $handleMatch = preg_match('/(?:[a-zA-Z]*\.)+([a-zA-Z](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)/', $userId, $handleRes);
        $didMatch = preg_match('/did:plc:[a-z2-7]{24}/', $userId);
        $exclude = ['alt', 'arpa', 'example', 'internal', 'invalid', 'local', 'localhost', 'onion'];

        $did = '';
        if ($handleMatch === 1 && isset($handleRes[1]) === true && in_array($handleRes[1], $exclude, true) === false) {
            $did = $this->resolveHandle($userId);
        } elseif ($didMatch === 1) {
            $did = $userId;
        } else {
            throwClientException('Invalid ATproto handle or DID provided.');
        }

        $filterInput = $this->getInput('feed_filter');
        $filter = (is_string($filterInput) === true && $filterInput !== '') ? $filterInput : 'posts_and_author_threads';

        $replyContextInput = $this->getInput('include_reply_context');
        $replyContext = $replyContextInput === true || (is_string($replyContextInput) === true && $replyContextInput !== '');

        $includeRepostsInput = $this->getInput('include_reposts');
        $includeReposts = $includeRepostsInput === true || (is_string($includeRepostsInput) === true && $includeRepostsInput !== '');

        $verboseTitleInput = $this->getInput('verbose_title');
        $verboseTitle = $verboseTitleInput === true || (is_string($verboseTitleInput) === true && $verboseTitleInput !== '');

        $this->profile = $this->getProfile($did);
        $authorFeed = $this->getAuthorFeed($did, $filter);

        $feedItems = $authorFeed['feed'] ?? [];
        if (is_array($feedItems) === false) {
            return;
        }

        foreach ($feedItems as $post) {
            if ($includeReposts === false && isset($post['reason']['$type']) === true && str_contains((string)$post['reason']['$type'], 'reasonRepost') === true) {
                continue;
            }

            $postRecord = $post['post']['record'] ?? [];
            if (is_array($postRecord) === false) {
                continue;
            }

            $postUriParts = explode('app.bsky.feed.post/', (string)($post['post']['uri'] ?? ''));
            $postId = end($postUriParts);
            $postAuthorInfo = $this->fallbackAuthor($post['post']['author'] ?? [], 'url');

            $item = [];
            $item['uri'] = self::URI . '/profile/' . $postAuthorInfo . '/post/' . $postId;

            if ($verboseTitle === true) {
                $item['title'] = $this->generateVerboseTitle($post);
            } else {
                $item['title'] = strtok((string)($postRecord['text'] ?? ''), "\n");
            }

            $createdAt = $postRecord['createdAt'] ?? '';
            $parsedTime = strtotime((string)$createdAt);
            $item['timestamp'] = ($parsedTime !== false) ? $parsedTime : time();
            $item['author'] = $this->fallbackAuthor($post['post']['author'] ?? [], 'display');

            $postAuthorDID = (string)($post['post']['author']['did'] ?? '');
            $postAuthorHandleRaw = (string)($post['post']['author']['handle'] ?? '');
            $postAuthorHandle = $postAuthorHandleRaw !== 'handle.invalid' ? '<i>@' . $postAuthorHandleRaw . '</i>' : '';
            $postDisplayName = e((string)($post['post']['author']['displayName'] ?? ''));
            $postUri = $item['uri'];

            $description = '<p>';
            $description .= $this->getPostDescription(
                $postDisplayName,
                $postAuthorHandle,
                $postUri,
                $postRecord,
                'post'
            );

            $recordEmbed = $postRecord['embed'] ?? [];
            if (is_array($recordEmbed) === true) {
                $description .= $this->renderEmbedExternal($recordEmbed, $postAuthorDID);
                $viewEmbed = $post['post']['embed'] ?? [];
                if (is_array($viewEmbed) === true) {
                    $description .= $this->renderImages($viewEmbed);
                }
                $description .= $this->renderEmbedVideo($recordEmbed, $postAuthorDID);
            }
            $description .= '</p>';

            if (
                isset($postRecord['embed']) === true &&
                isset($postRecord['embed']['$type']) === true &&
                (
                    (string)$postRecord['embed']['$type'] === 'app.bsky.embed.record' ||
                    (string)$postRecord['embed']['$type'] === 'app.bsky.embed.recordWithMedia'
                ) &&
                isset($post['post']['embed']['record']) === true
            ) {
                $description .= '<p>';
                $quotedRecord = $post['post']['embed']['record']['record'] ?? $post['post']['embed']['record'];

                if (is_array($quotedRecord) === true) {
                    if (isset($quotedRecord['notFound']) === true && $quotedRecord['notFound'] === true) {
                        $description .= 'Quoted post deleted.';
                    } elseif (isset($quotedRecord['detached']) === true && $quotedRecord['detached'] === true) {
                        $uriExplode = explode('/', (string)($quotedRecord['uri'] ?? ''));
                        $uriReconstructed = self::URI . '/profile/' . ($uriExplode[2] ?? '') . '/post/' . ($uriExplode[4] ?? '');
                        $description .= '<a href="' . $uriReconstructed . '">Quoted post detached.</a>';
                    } elseif (isset($quotedRecord['blocked']) === true && $quotedRecord['blocked'] === true) {
                        $description .= 'Author of quoted post has blocked OP.';
                    } elseif (
                        (($quotedRecord['$type'] ?? '') === 'app.bsky.feed.defs#generatorView') ||
                        (($quotedRecord['$type'] ?? '') === 'app.bsky.graph.defs#listView')
                    ) {
                        $description .= $this->getListFeedDescription($quotedRecord);
                    } elseif (
                        (($quotedRecord['$type'] ?? '') === 'app.bsky.graph.starterpack') ||
                        (($quotedRecord['$type'] ?? '') === 'app.bsky.graph.defs#starterPackViewBasic')
                    ) {
                        $description .= $this->getStarterPackDescription($post['post']['embed']['record'] ?? []);
                    } else {
                        $quotedAuthorDid = (string)($quotedRecord['author']['did'] ?? '');
                        $quotedDisplayName = e((string)($quotedRecord['author']['displayName'] ?? ''));
                        $quotedAuthorHandleRaw = (string)($quotedRecord['author']['handle'] ?? '');
                        $quotedAuthorHandle = $quotedAuthorHandleRaw !== 'handle.invalid' ? '<i>@' . $quotedAuthorHandleRaw . '</i>' : '';

                        $parts = explode('/', (string)($quotedRecord['uri'] ?? ''));
                        $quotedPostId = end($parts);
                        $quotedPostUri = self::URI . '/profile/' . $this->fallbackAuthor($quotedRecord['author'] ?? [], 'url') . '/post/' . $quotedPostId;

                        $description .= $this->getPostDescription(
                            $quotedDisplayName,
                            $quotedAuthorHandle,
                            $quotedPostUri,
                            $quotedRecord,
                            'quote'
                        );

                        $quotedEmbed = $quotedRecord['value']['embed'] ?? [];
                        if (is_array($quotedEmbed) === true) {
                            $description .= $this->renderEmbedExternal($quotedEmbed, $quotedAuthorDid);
                            $description .= $this->renderEmbedVideo($quotedEmbed, $quotedAuthorDid);
                            $description .= $this->renderImagesFromViews($quotedRecord['embeds'] ?? []);
                        }
                    }
                }
                $description .= '</p>';
            }

            if ($replyContext === true && isset($post['reply']['parent']) === true) {
                $replyPost = $post['reply']['parent'];
                $description .= '<hr/>';
                $description .= '<p>';

                if (is_array($replyPost) === true) {
                    if (isset($replyPost['notFound']) === true && $replyPost['notFound'] === true) {
                        $description .= 'Replied to post was deleted.';
                    } elseif (isset($replyPost['blocked']) === true && $replyPost['blocked'] === true) {
                        $description .= 'Author of replied to post has blocked OP.';
                    } else {
                        $replyPostRecord = $replyPost['record'] ?? [];
                        $replyPostAuthorDID = (string)($replyPost['author']['did'] ?? '');
                        $replyPostAuthorHandleRaw = (string)($replyPost['author']['handle'] ?? '');
                        $replyPostAuthorHandle = $replyPostAuthorHandleRaw !== 'handle.invalid' ? '<i>@' . $replyPostAuthorHandleRaw . '</i>' : '';
                        $replyPostDisplayName = e((string)($replyPost['author']['displayName'] ?? ''));
                        $replyPostUriParts = explode('app.bsky.feed.post/', (string)($replyPost['uri'] ?? ''));
                        $replyPostUri = self::URI . '/profile/' . $this->fallbackAuthor($replyPost['author'] ?? [], 'url') . '/post/' . end($replyPostUriParts);

                        if (is_array($replyPostRecord) === true) {
                            $description .= $this->getPostDescription(
                                $replyPostDisplayName,
                                $replyPostAuthorHandle,
                                $replyPostUri,
                                $replyPostRecord,
                                'reply'
                            );

                            $replyEmbed = $replyPostRecord['embed'] ?? [];
                            if (is_array($replyEmbed) === true) {
                                $description .= $this->renderEmbedExternal($replyEmbed, $replyPostAuthorDID);
                                $replyView = $replyPost['embed'] ?? [];
                                if (is_array($replyView) === true) {
                                    $description .= $this->renderImages($replyView);
                                }
                                $description .= $this->renderEmbedVideo($replyEmbed, $replyPostAuthorDID);
                            }
                        }
                        $description .= '</p>';

                        if (
                            isset($replyPostRecord['embed']['$type']) === true &&
                            (
                                (string)$replyPostRecord['embed']['$type'] === 'app.bsky.embed.record' ||
                                (string)$replyPostRecord['embed']['$type'] === 'app.bsky.embed.recordWithMedia'
                            ) &&
                            isset($replyPost['embed']['record']) === true
                        ) {
                            $description .= '<p>';
                            $replyQuotedRecord = $replyPost['embed']['record']['record'] ?? $replyPost['embed']['record'];

                            if (is_array($replyQuotedRecord) === true) {
                                if (isset($replyQuotedRecord['notFound']) === true && $replyQuotedRecord['notFound'] === true) {
                                    $description .= 'Quoted post deleted.';
                                } elseif (isset($replyQuotedRecord['detached']) === true && $replyQuotedRecord['detached'] === true) {
                                    $uriExplode = explode('/', (string)($replyQuotedRecord['uri'] ?? ''));
                                    $uriReconstructed = self::URI . '/profile/' . ($uriExplode[2] ?? '') . '/post/' . ($uriExplode[4] ?? '');
                                    $description .= '<a href="' . $uriReconstructed . '">Quoted post detached.</a>';
                                } elseif (isset($replyQuotedRecord['blocked']) === true && $replyQuotedRecord['blocked'] === true) {
                                    $description .= 'Author of replied to post has blocked OP.';
                                } elseif (
                                    (($replyQuotedRecord['$type'] ?? '') === 'app.bsky.feed.defs#generatorView') ||
                                    (($replyQuotedRecord['$type'] ?? '') === 'app.bsky.graph.defs#listView')
                                ) {
                                    $description .= $this->getListFeedDescription($replyQuotedRecord);
                                } elseif (
                                    (($replyQuotedRecord['$type'] ?? '') === 'app.bsky.graph.starterpack') ||
                                    (($replyQuotedRecord['$type'] ?? '') === 'app.bsky.graph.defs#starterPackViewBasic')
                                ) {
                                    $description .= $this->getStarterPackDescription($replyPost['embed']['record'] ?? []);
                                } else {
                                    $rqAuthorDid = (string)($replyQuotedRecord['author']['did'] ?? '');
                                    $rqDisplayName = e((string)($replyQuotedRecord['author']['displayName'] ?? ''));
                                    $rqAuthorHandleRaw = (string)($replyQuotedRecord['author']['handle'] ?? '');
                                    $rqAuthorHandle = $rqAuthorHandleRaw !== 'handle.invalid' ? '<i>@' . $rqAuthorHandleRaw . '</i>' : '';

                                    $rqParts = explode('/', (string)($replyQuotedRecord['uri'] ?? ''));
                                    $rqPostId = end($rqParts);
                                    $rqPostUri = self::URI . '/profile/' . $this->fallbackAuthor($replyQuotedRecord['author'] ?? [], 'url') . '/post/' . $rqPostId;

                                    $description .= $this->getPostDescription(
                                        $rqDisplayName,
                                        $rqAuthorHandle,
                                        $rqPostUri,
                                        $replyQuotedRecord,
                                        'quote'
                                    );

                                    $rqEmbed = $replyQuotedRecord['value']['embed'] ?? [];
                                    if (is_array($rqEmbed) === true) {
                                        $description .= $this->renderEmbedExternal($rqEmbed, $rqAuthorDid);
                                        $description .= $this->renderEmbedVideo($rqEmbed, $rqAuthorDid);
                                        $description .= $this->renderImagesFromViews($replyQuotedRecord['embeds'] ?? []);
                                    }
                                }
                            }
                            $description .= '</p>';
                        }
                    }
                }
            }

            $item['content'] = $description;
            $this->items[] = $item;
        }
    }

    /**
     * Render an external-link embed (plain or recordWithMedia) from a record embed.
     *
     * @param array<string, mixed> $embed
     */
    private function renderEmbedExternal(array $embed, string $did): string
    {
        $type = (string)($embed['$type'] ?? '');

        if ($type === 'app.bsky.embed.external') {
            $external = $embed['external'] ?? [];
            return is_array($external) === true ? $this->parseExternal($external, $did) : '';
        }

        if ($type === 'app.bsky.embed.recordWithMedia' && (string)($embed['media']['$type'] ?? '') === 'app.bsky.embed.external') {
            $external = $embed['media']['external'] ?? [];
            return is_array($external) === true ? $this->parseExternal($external, $did) : '';
        }

        return '';
    }

    /**
     * Render a video embed (plain or recordWithMedia) from a record embed.
     *
     * @param array<string, mixed> $embed
     */
    private function renderEmbedVideo(array $embed, string $did): string
    {
        $type = (string)($embed['$type'] ?? '');
        $video = null;

        if ($type === 'app.bsky.embed.video') {
            $video = $embed['video'] ?? null;
        } elseif ($type === 'app.bsky.embed.recordWithMedia' && (string)($embed['media']['$type'] ?? '') === 'app.bsky.embed.video') {
            $video = $embed['media']['video'] ?? null;
        }

        return is_array($video) === true ? $this->getPostVideoDescription($video, $did) : '';
    }

    /**
     * Render images from a single view embed (items / images / media.images).
     *
     * @param array<string, mixed> $viewEmbed
     */
    private function renderImages(array $viewEmbed): string
    {
        $images = $viewEmbed['items'] ?? $viewEmbed['images'] ?? $viewEmbed['media']['images'] ?? [];
        if (is_array($images) === false) {
            return '';
        }

        $out = '';
        foreach ($images as $image) {
            if (is_array($image) === true) {
                $out .= $this->getPostImageDescription($image);
            }
        }
        return $out;
    }

    /**
     * Render images from an array of view embeds (gallery#view / images#view /
     * recordWithMedia#view), as used by quoted records.
     */
    private function renderImagesFromViews(mixed $embeds): string
    {
        if (is_array($embeds) === false) {
            return '';
        }

        $out = '';
        foreach ($embeds as $embed) {
            if (is_array($embed) === false) {
                continue;
            }
            $type = (string)($embed['$type'] ?? '');
            if (
                $type === 'app.bsky.embed.gallery#view'
                || $type === 'app.bsky.embed.images#view'
                || ($type === 'app.bsky.embed.recordWithMedia#view' && (string)($embed['media']['$type'] ?? '') === 'app.bsky.embed.images#view')
            ) {
                $out .= $this->renderImages($embed);
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $video
     */
    private function getPostVideoDescription(array $video, string $authorDID): string
    {
        $videoCID = (string)($video['ref']['$link'] ?? '');
        $videoMime = (string)($video['mimeType'] ?? '');
        $thumbnail = "poster=\"https://video.bsky.app/watch/{$authorDID}/{$videoCID}/thumbnail.jpg\"";
        $videoURL = "https://bsky.social/xrpc/com.atproto.sync.getBlob?did={$authorDID}&cid={$videoCID}";
        return "<figure><video loop {$thumbnail} preload=\"none\" controls src=\"{$videoURL}\" type=\"{$videoMime}\"/></figure>";
    }

    /**
     * @param array<string, mixed> $image
     */
    private function getPostImageDescription(array $image): string
    {
        $thumbnailUrl = (string)($image['thumb'] ?? $image['thumbnail'] ?? '');
        $fullsizeUrl = (string)($image['fullsize'] ?? '');
        $altText = (string)($image['alt'] ?? '');
        $alt = $altText !== '' ? '<figcaption>' . e($altText) . '</figcaption>' : '';
        return "<figure><a href=\"{$fullsizeUrl}\"><img src=\"{$thumbnailUrl}\"></a>{$alt}</figure>";
    }

    /**
     * @param array<string, mixed> $postRecord
     */
    private function getPostDescription(
        string $postDisplayName,
        string $postAuthorHandle,
        string $postUri,
        array $postRecord,
        string $type
    ): string {
        $description = '';
        if ($type === 'quote') {
            $postType = isset($postRecord['reply']) === true ? 'reply' : 'post';
            $description .= "<a href=\"{$postUri}\">Quoted {$postType}</a> from <b>{$postDisplayName}</b> {$postAuthorHandle}:<br>";
        } elseif ($type === 'reply') {
            $postType = isset($postRecord['reply']) === true ? 'reply' : 'post';
            $description .= "Replying to <b>{$postDisplayName}</b> {$postAuthorHandle}'s <a href=\"{$postUri}\">{$postType}</a>:<br>";
        } else {
            $postType = isset($postRecord['reply']) === true ? 'replied' : 'posted';
            $description .= "<b>{$postDisplayName}</b> {$postAuthorHandle} <a href=\"{$postUri}\">{$postType}</a>:<br>";
        }
        $description .= $this->textToDescription($postRecord);
        return $description;
    }

    /**
     * @param array<string, mixed> $author
     */
    private function fallbackAuthor(array $author, string $reason): string
    {
        if (($author['handle'] ?? '') === 'handle.invalid') {
            if ($reason === 'url') {
                return (string)($author['did'] ?? '');
            }
            if ($reason === 'display') {
                return e((string)($author['displayName'] ?? ''));
            }
        }
        return (string)($author['handle'] ?? '');
    }

    /**
     * @param array<string, mixed> $post
     */
    private function generateVerboseTitle(array $post): string
    {
        $title = '';
        if (isset($post['reason']['$type']) === true && str_contains((string)$post['reason']['$type'], 'reasonRepost') === true) {
            $title .= 'Repost by ' . $this->fallbackAuthor($post['reason']['by'] ?? [], 'display');
            if (isset($post['reply']) === true) {
                $title .= ', reply by ';
            } else {
                $title .= ', post by ';
            }
            $title .= $this->fallbackAuthor($post['post']['author'] ?? [], 'display');
        } else {
            if (isset($post['reply']) === true) {
                $title .= 'Reply by ' . $this->fallbackAuthor($post['post']['author'] ?? [], 'display');
            } else {
                $title .= 'Post by ' . $this->fallbackAuthor($post['post']['author'] ?? [], 'display');
            }
        }

        if (isset($post['reply']) === true) {
            if (isset($post['reply']['parent']['blocked']) === true) {
                $replyAuthor = 'blocked user';
            } elseif (isset($post['reply']['parent']['notFound']) === true) {
                $replyAuthor = 'deleted post';
            } else {
                $replyAuthor = $this->fallbackAuthor($post['reply']['parent']['author'] ?? [], 'display');
            }
            $title .= ', replying to ' . $replyAuthor;
        }

        if (
            isset($post['post']['embed']['record']) === true &&
            (($post['post']['embed']['record']['$type'] ?? '') !== 'app.bsky.feed.defs#generatorView') &&
            (($post['post']['embed']['record']['$type'] ?? '') !== 'app.bsky.graph.defs#listView') &&
            (($post['post']['embed']['record']['$type'] ?? '') !== 'app.bsky.graph.defs#starterPackViewBasic')
        ) {
            if (isset($post['post']['embed']['record']['blocked']) === true) {
                $quotedAuthor = 'blocked user';
            } elseif (isset($post['post']['embed']['record']['notFound']) === true) {
                $quotedAuthor = 'deleted post';
            } elseif (isset($post['post']['embed']['record']['detached']) === true) {
                $quotedAuthor = 'detached post';
            } else {
                $quotedAuthorRecord = $post['post']['embed']['record']['record'] ?? $post['post']['embed']['record'];
                $quotedAuthor = $this->fallbackAuthor($quotedAuthorRecord['author'] ?? $quotedAuthorRecord, 'display');
            }
            $title .= ', quoting ' . $quotedAuthor;
        }
        return $title;
    }

    private function resolveHandle(string $handle): string
    {
        $uri = 'https://public.api.bsky.app/xrpc/com.atproto.identity.resolveHandle?handle=' . urlencode($handle);

        $cached = $this->loadCacheValue($uri);
        if (is_array($cached) === true && isset($cached['did']) === true) {
            return (string)$cached['did'];
        }

        $response = getContents($uri);
        if ($response === '') {
            throwClientException('Failed to resolve Bluesky handle.');
        }

        $data = json_decode($response, true);
        if (is_array($data) === false || isset($data['did']) === false) {
            throwClientException('Failed to resolve Bluesky handle.');
        }

        $this->saveCacheValue($uri, $data, 7 * 24 * 60 * 60);
        return (string)$data['did'];
    }

    /**
     * @return array<string, mixed>
     */
    private function getProfile(string $did): array
    {
        $uri = 'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile?actor=' . urlencode($did);

        $cached = $this->loadCacheValue($uri);
        if (is_array($cached) === true && isset($cached['did']) === true) {
            return $cached;
        }

        $response = getContents($uri);
        if ($response === '') {
            return [];
        }

        $data = json_decode($response, true);
        if (is_array($data) === false) {
            return [];
        }

        if (isset($data['did']) === true && (string)$data['did'] === $did) {
            $this->saveCacheValue($uri, $data, 86400);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function getAuthorFeed(string $did, string $filter): array
    {
        $uri = 'https://public.api.bsky.app/xrpc/app.bsky.feed.getAuthorFeed?actor=' . urlencode($did) . '&filter=' . urlencode($filter) . '&limit=30';

        $response = getContents($uri);
        if ($response === '') {
            return [];
        }

        $data = json_decode($response, true);
        if (is_array($data) === false) {
            return [];
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function getListFeedDescription(array $record): string
    {
        $avatar = isset($record['avatar']) === true ? '<img src="' . preg_replace('/\/img\/avatar\//', '/img/avatar_thumbnail/', (string)$record['avatar']) . '">' : '';
        $feedViewName = e((string)($record['displayName'] ?? $record['name'] ?? ''));
        $feedViewDescription = e((string)($record['description'] ?? ''));
        $authorDisplayName = e((string)($record['creator']['displayName'] ?? ''));
        $authorHandle = e((string)($record['creator']['handle'] ?? ''));
        $likeCount = isset($record['likeCount']) === true ? '<br>Liked by ' . e((string)$record['likeCount']) . ' users' : '';

        preg_match('/\/([^\/]+)$/', (string)($record['uri'] ?? ''), $matches);
        $uriId = $matches[1] ?? '';

        if (($record['purpose'] ?? '') === 'app.bsky.graph.defs#modlist') {
            $typeURL = '/lists/';
            $typeDesc = 'moderation list';
        } elseif (($record['purpose'] ?? '') === 'app.bsky.graph.defs#curatelist') {
            $typeURL = '/lists/';
            $typeDesc = 'list';
        } else {
            $typeURL = '/feed/';
            $typeDesc = 'feed';
        }

        $uri = e('https://bsky.app/profile/' . (string)($record['creator']['did'] ?? '') . $typeURL . $uriId);

        return <<<END
<blockquote>
<b><a href="{$uri}">{$feedViewName}</a></b><br/>
Bluesky {$typeDesc} by <b>{$authorDisplayName}</b> <i>@{$authorHandle}</i>
<figure>
{$avatar}
<figcaption>{$feedViewDescription}{$likeCount}</figcaption>
</figure>
</blockquote>
END;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function getStarterPackDescription(array $record): string
    {
        if (isset($record['record']) === false) {
            return 'Failed to get starter pack information.';
        }
        $starterpackRecord = $record['record'];
        $starterpackName = e((string)($starterpackRecord['name'] ?? ''));
        $starterpackDescription = e((string)($starterpackRecord['description'] ?? ''));
        $creatorDisplayName = e((string)($record['creator']['displayName'] ?? ''));
        $creatorHandle = e((string)($record['creator']['handle'] ?? ''));

        preg_match('/\/([^\/]+)$/', (string)($starterpackRecord['list'] ?? ''), $matches);
        $listId = $matches[1] ?? '';
        $uri = e('https://bsky.app/starter-pack/' . (string)($record['creator']['did'] ?? '') . '/' . $listId);

        return <<<END
<blockquote>
<b><a href="{$uri}">{$starterpackName}</a></b><br/>
Bluesky starter pack by <b>{$creatorDisplayName}</b> <i>@{$creatorHandle}</i><br/>
{$starterpackDescription}
</blockquote>
END;
    }
}
