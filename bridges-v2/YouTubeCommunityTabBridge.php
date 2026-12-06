<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function extract_spa_json_object;
use function handleYoutube;
use function truncate;

final class YouTubeCommunityTabBridge extends BridgeAbstract
{
    public const NAME = 'YouTube Posts Tab';
    public const URI = 'https://www.youtube.com';
    public const DESCRIPTION = 'Returns posts from a channel\'s posts tab';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'By channel ID' => [
            'channel' => [
                'name' => 'Channel ID',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'UCULkRHBdLC5ZcEQBaL0oYHQ',
            ],
        ],
        'By username' => [
            'username' => [
                'name' => 'Username',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'YouTubeUK',
            ],
        ],
    ];

    private string $feedUrl = '';
    private string $feedName = '';

    public function collectData(): void
    {
        $username = $this->getInput('username');

        if (is_string($username) === true && $username !== '') {
            try {
                $this->feedUrl = $this->buildPostsUri($username, 'c');
                $html = getContents($this->feedUrl);
            } catch (\HttpException) {
                $this->feedUrl = $this->buildPostsUri($username, 'user');
                $html = getContents($this->feedUrl);
            }
        } else {
            $this->feedUrl = $this->buildPostsUri((string) $this->getInput('channel'), 'channel');
            $html = getContents($this->feedUrl);
        }

        $json = extract_spa_json_object($html, 'ytInitialData');
        if ($json === null) {
            throwServerException('Failed to extract data from page');
        }

        $this->feedName = (string) (
            $json->header->c4TabbedHeaderRenderer->title ?? $json->header->pageHeaderRenderer->pageTitle ?? $json->metadata->channelMetadataRenderer->title ?? $json->microformat->microformatDataRenderer->title ?? ''
        );

        $posts = $this->findPostsContents($json);
        if ($posts === null) {
            throwServerException('Channel does not have a posts tab');
        }
        if (is_array($posts) === false) {
            return;
        }

        foreach ($posts as $post) {
            if (isset($post->backstagePostThreadRenderer) === false) {
                continue;
            }

            $details = $post->backstagePostThreadRenderer->post->backstagePostRenderer ?? $post->backstagePostThreadRenderer->post->sharedPostRenderer ?? null;
            if ($details === null) {
                continue;
            }

            $postId = $details->postId ?? '';
            if (is_string($postId) === false || $postId === '') {
                continue;
            }

            $postUri = self::URI . '/post/' . $postId;
            $author = $details->authorText->runs[0]->text ?? null;
            $title = '';
            $content = '<p><a href="' . e($postUri) . '">' . e($postUri) . '</a></p>';

            if (isset($details->contentText->runs) === true) {
                $text = $this->getText($details->contentText->runs);
                $title = $this->ellipsisTitle($text);
                $content = $text;
            }

            $attachment = $details->backstageAttachment ?? null;
            $content .= $this->attachmentContent($attachment);
            if ($title === '') {
                $title = $this->attachmentTitle($attachment);
            }

            $item = [
                'uri' => $postUri,
                'uid' => $postUri,
                'author' => is_string($author) === true ? $author : null,
                'title' => $title,
                'content' => $content,
            ];

            $dateText = $details->publishedTimeText->runs[0]->text ?? null;
            if (is_string($dateText) === true) {
                $date = strtotime(str_replace(' (edited)', '', $dateText));
                if ($date !== false) {
                    $item['timestamp'] = $date;
                }
            }

            $this->items[] = $item;
        }
    }

    public function getURI(): string
    {
        if ($this->feedUrl !== '') {
            return $this->feedUrl;
        }
        return parent::getURI();
    }

    public function getName(): string
    {
        if ($this->feedName !== '') {
            return $this->feedName . ' - YouTube Posts Tab';
        }
        return parent::getName();
    }

    private function buildPostsUri(string $value, string $type): string
    {
        return self::URI . '/' . $type . '/' . $value . '/posts';
    }

    private function findPostsContents(mixed $json): mixed
    {
        $tabs = $json->contents->twoColumnBrowseResultsRenderer->tabs ?? [];
        if (is_array($tabs) === false) {
            return null;
        }
        foreach ($tabs as $tab) {
            $url = $tab->tabRenderer->endpoint->commandMetadata->webCommandMetadata->url ?? '';
            if (is_string($url) === true && str_ends_with($url, 'posts') === true) {
                return $tab->tabRenderer->content->sectionListRenderer->contents[0]->itemSectionRenderer->contents ?? [];
            }
        }
        return null;
    }

    private function getText(mixed $runs): string
    {
        if (is_array($runs) === false) {
            return '';
        }
        $text = '';
        foreach ($runs as $part) {
            $url = $part->navigationEndpoint->browseEndpoint->canonicalBaseUrl ?? $part->navigationEndpoint->urlEndpoint->url ?? $part->navigationEndpoint->commandMetadata->webCommandMetadata->url ?? null;
            $text .= $this->formatUrls((string) ($part->text ?? ''), is_string($url) === true ? $url : null);
        }
        return nl2br($text);
    }

    private function attachmentContent(mixed $attachments): string
    {
        if (isset($attachments->videoRenderer->videoId) === true) {
            return handleYoutube((string) $attachments->videoRenderer->videoId);
        }

        if (isset($attachments->backstageImageRenderer) === true) {
            $url = $this->lastImageUrl($attachments->backstageImageRenderer);
            return $url !== '' ? '<p><img src="' . e($url) . '"></p>' : '';
        }

        if (isset($attachments->pollRenderer) === true) {
            $choices = '';
            $options = $attachments->pollRenderer->choices ?? [];
            if (is_array($options) === true) {
                foreach ($options as $choice) {
                    $choices .= '<li>' . e((string) ($choice->text->runs[0]->text ?? '')) . '</li>';
                }
            }
            $votes = (string) ($attachments->pollRenderer->totalVotes->simpleText ?? '');
            return '<hr><p>Poll (' . e($votes) . ')</p><ul>' . $choices . '</ul>';
        }

        $images = $attachments->postMultiImageRenderer->images ?? null;
        if (is_array($images) === true) {
            $content = '';
            foreach ($images as $image) {
                $url = $this->lastImageUrl($image->backstageImageRenderer ?? null);
                if ($url !== '') {
                    $content .= '<p><img src="' . e($url) . '"></p>';
                }
            }
            return $content;
        }

        return '';
    }

    private function attachmentTitle(mixed $attachments): string
    {
        if (isset($attachments->videoRenderer->videoId) === true) {
            return $this->feedName . ' posted a video';
        }
        if (isset($attachments->backstageImageRenderer) === true) {
            return $this->feedName . ' posted an image';
        }
        if (isset($attachments->pollRenderer) === true) {
            return $this->feedName . ' posted a poll';
        }
        $images = $attachments->postMultiImageRenderer->images ?? null;
        if (is_array($images) === true) {
            return $this->feedName . ' posted ' . count($images) . ' images';
        }
        return '';
    }

    private function lastImageUrl(mixed $renderer): string
    {
        $thumbnails = $renderer->image->thumbnails ?? [];
        if (is_array($thumbnails) === false || $thumbnails === []) {
            return '';
        }
        $last = $thumbnails[array_key_last($thumbnails)];
        $url = $last->url ?? null;
        return is_string($url) === true ? $url : '';
    }

    private function ellipsisTitle(string $text): string
    {
        return truncate(strip_tags($text), 100);
    }

    private function formatUrls(string $content, ?string $url): string
    {
        if ($url === null) {
            $url = $content;
        }

        if (str_starts_with($url, '/') === true) {
            $url = self::URI . $url;
        } elseif (str_starts_with($url, 'https://www.youtube.com/redirect?') === true) {
            $query = substr($url, strlen('https://www.youtube.com/redirect?'));
            $params = [];
            parse_str($query, $params);
            $q = $params['q'] ?? '';
            if (is_string($q) === true && str_starts_with($q, rtrim($content, '.')) === true) {
                $url = $q;
            }
        }

        if (filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return '<a href="' . e($url) . '" target="_blank">' . e($content) . '</a>';
        }

        return e($content);
    }
}
