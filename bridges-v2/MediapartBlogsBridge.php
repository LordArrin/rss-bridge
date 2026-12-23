<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function urljoin;

final class MediapartBlogsBridge extends BridgeAbstract
{
    public const NAME = 'Mediapart Blogs';
    public const URI = 'https://blogs.mediapart.fr';
    public const DESCRIPTION = 'Returns posts from a Mediapart blog';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        [
            'slug' => [
                'name' => 'Blog Slug',
                'type' => 'text',
                'title' => 'Blog user name',
                'required' => true,
                'exampleValue' => 'jean-vincot',
            ],
        ],
    ];

    public function getName(): string
    {
        $slugInput = $this->getInput('slug');

        if (is_string($slugInput) === true && $slugInput !== '') {
            return self::NAME . ' | ' . $slugInput;
        }

        return parent::getName();
    }

    public function collectData(): void
    {
        $slugInput = $this->getInput('slug');
        if (is_string($slugInput) === false || $slugInput === '') {
            throwClientException('Blog slug is required');
        }

        $slug = trim($slugInput);
        $url = self::URI . '/' . $slug . '/blog';

        $htmlString = getContents($url);
        if ($htmlString === '') {
            throwServerException('Failed to fetch blog page');
        }
        $dom = parseHtmlDocument($htmlString);

        $posts = $dom->querySelectorAll('ul.post-list li');
        if (count($posts) === 0) {
            throwServerException('No posts found on the blog page');
        }

        foreach ($posts as $element) {
            $titleLink = $element->querySelector('h3.title a');
            if ($titleLink === null) {
                continue;
            }
            $title = trim($titleLink->textContent ?? '');
            $href = trim($titleLink->getAttribute('href') ?? '');
            if ($title === '' || $href === '') {
                continue;
            }
            $uri = urljoin(self::URI, $href);

            $authorNode = $element->querySelector('.author .subscriber');
            $author = $authorNode !== null ? trim($authorNode->textContent ?? '') : '';

            $timeNode = $element->querySelector('.author time');
            $timestamp = null;
            $datetime = $timeNode !== null ? trim($timeNode->getAttribute('datetime') ?? '') : '';
            if ($datetime !== '') {
                $parsed = strtotime($datetime);
                if ($parsed !== false) {
                    $timestamp = $parsed;
                }
            }

            // Drop the metadata line (date / author / comments / recommendations)
            // and the title heading; the remaining markup is the post teaser.
            foreach ($element->querySelectorAll('.author, h3.title') as $junk) {
                $junk->remove();
            }
            $content = trim($element->innerHTML);
            if ($content === '') {
                $content = '<p>' . e($title) . '</p>';
            }

            $item = [
                'title' => $title,
                'uri' => $uri,
                'content' => $content,
                'uid' => $uri,
            ];
            if ($author !== '') {
                $item['author'] = $author;
            }
            if ($timestamp !== null) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No valid posts could be extracted');
        }
    }
}
