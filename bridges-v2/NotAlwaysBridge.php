<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

final class NotAlwaysBridge extends BridgeAbstract
{
    public const NAME = 'Not Always family';
    public const URI = 'https://notalwaysright.com/';
    public const DESCRIPTION = 'Returns the latest stories';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    private const array CSS = [
        'img' => 'display: block; float: none; clear: both; max-width: 800px; width: auto; height: auto; margin: 16px 0; padding: 0;',
    ];

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    public const PARAMETERS = [
        [
            'filter' => [
                'type' => 'list',
                'name' => 'Filter',
                'values' => [
                    'All' => '',
                    'Right' => 'right',
                    'Working' => 'working',
                    'Romantic' => 'romantic',
                    'Related' => 'related',
                    'Learning' => 'learning',
                    'Hopeless' => 'hopeless',
                    'Healthy' => 'healthy',
                    'Legal' => 'legal',
                    'Friendly' => 'friendly',
                    'Unfiltered' => 'unfiltered',
                ],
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
        ],
    ];

    public function collectData(): void
    {
        $html = $this->fetchContents($this->getURI());

        if ($html === '') {
            throwServerException('Empty response from NotAlways page');
        }

        $dom = parseHtmlDocument($html);

        $posts = $dom->querySelectorAll('.post');

        foreach ($posts as $post) {
            if ($post instanceof \Dom\Element === false) {
                continue;
            }

            $item = $this->parsePost($post);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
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
     * @return array{uri: string, title: string, content: string, uid: string}|null
     */
    private function parsePost(\Dom\Element $post): ?array
    {
        $h1 = $post->querySelector('h1');
        if ($h1 === null) {
            return null;
        }

        $link = $h1->querySelector('a');
        if ($link === null) {
            return null;
        }

        $href = $link->getAttribute('href') ?? '';
        if ($href === '') {
            return null;
        }

        $title = trim($link->textContent ?? '');

        $postHeader = $post->querySelector('.post_header');
        $storyContent = $post->querySelector('.storycontent');

        $content = '';

        if ($postHeader !== null) {
            $content .= $postHeader->innerHTML;
        }

        $content .= '<br/><br/>';

        if ($storyContent !== null) {
            $this->limitImageSize($storyContent);
            $content .= $storyContent->innerHTML;
        }

        return [
            'uri' => $href,
            'title' => $title,
            'content' => $content,
            'uid' => md5($href),
        ];
    }

    private function limitImageSize(\Dom\Element $element): void
    {
        $images = $element->querySelectorAll('img');
        foreach ($images as $img) {
            if ($img instanceof \Dom\Element === true) {
                $img->setAttribute('style', self::CSS['img']);
            }
        }
    }

    public function getName(): string
    {
        $filterInput = $this->getInput('filter');
        if (is_string($filterInput) === true && $filterInput !== '') {
            return $filterInput . ' - NotAlways';
        }

        return parent::getName();
    }

    public function getURI(): string
    {
        $filterInput = $this->getInput('filter');
        if (is_string($filterInput) === true && $filterInput !== '') {
            return self::URI . $filterInput . '/';
        }

        return parent::getURI();
    }
}
