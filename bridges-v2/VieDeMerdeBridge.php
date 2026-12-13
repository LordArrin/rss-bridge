<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function urljoin;

final class VieDeMerdeBridge extends BridgeAbstract
{
    public const NAME = 'VieDeMerde';
    public const URI = 'https://www.viedemerde.fr';
    public const DESCRIPTION = 'Returns latest quotes from VieDeMerde.';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 7200;

    private const int ITEM_LIMIT = 10;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    public const PARAMETERS = [
        '' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => 'direct',
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    public function collectData(): void
    {
        $dom = $this->fetchDom(self::URI);

        foreach ($dom->querySelectorAll('article.bg-white') as $quote) {
            $item = $this->extractQuoteItem($quote);
            if ($item === null) {
                continue;
            }

            $this->items[] = $item;

            if (count($this->items) >= self::ITEM_LIMIT) {
                break;
            }
        }

        if ($this->items === []) {
            throwServerException('No quotes could be extracted');
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf'], true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    private function fetchDom(string $url): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }

        return getProtectedSimpleHTMLDOM($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::CACHE_TIMEOUT,
        ]);
    }

    /**
     * @return array{uri: string, title: string, content: string, author: string, uid: string}|null
     */
    private function extractQuoteItem(\Dom\Element $quote): ?array
    {
        $titleNode = $quote->querySelector('h2');
        if ($titleNode === null) {
            return null;
        }

        $links = $quote->querySelectorAll('a');
        if ($links->length < 2) {
            return null;
        }

        $href = $links[0]->getAttribute('href') ?? '';
        if ($href === '') {
            return null;
        }

        $uri = urljoin(self::URI, $href);
        $content = e(trim($links[1]->textContent ?? ''));

        $voteButtons = $quote->querySelectorAll('.vote-btn');
        if ($voteButtons->length >= 1) {
            $content .= '<br>' . e(trim($voteButtons[0]->textContent ?? ''));
        }
        if ($voteButtons->length >= 2) {
            $content .= '<br>' . e(trim($voteButtons[1]->textContent ?? ''));
        }

        return [
            'uri' => $uri,
            'title' => trim($titleNode->textContent ?? ''),
            'content' => $content,
            'author' => trim($quote->querySelector('p')->textContent ?? ''),
            'uid' => $uri,
        ];
    }
}
