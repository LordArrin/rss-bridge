<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function urljoin;

final class HytaleBridge extends BridgeAbstract
{
    public const NAME = 'Hytale';
    public const URI = 'https://hytale.com/news';
    public const DESCRIPTION = 'All blog posts from Hytale\'s news blog';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const array CSS = [
        'img' => 'display: block; float: none; clear: both; max-width: 800px; width: auto; height: auto; margin: 16px 0; padding: 0;',
    ];

    private const string ARTICLES_CONTAINER_CLASS = 'space-y-0';
    private const string TITLE_SELECTOR = 'h2 a, h3 a, h4 a';
    private const string DESCRIPTION_SELECTOR = 'span.line-clamp-4';
    private const string AUTHOR_SELECTOR = 'span.text-right';

    public function collectData(): void
    {
        $html = getContents(self::URI);
        if ($html === '') {
            throwServerException('Empty response from Hytale news page');
        }

        $dom = parseHtmlDocument($html);
        $articlesContainer = $dom->querySelector('div.' . self::ARTICLES_CONTAINER_CLASS);
        if ($articlesContainer === null) {
            throwServerException('Articles container not found. The site may have changed its layout.');
        }

        foreach ($articlesContainer->querySelectorAll('article') as $article) {
            $this->addBlogPost($article);
        }

        if ($this->items === []) {
            throwServerException('No blog posts found. The site may have changed its layout.');
        }
    }

    private function addBlogPost(\Dom\Element $blogPost): void
    {
        $link = $blogPost->querySelector(self::TITLE_SELECTOR);
        if ($link === null) {
            return;
        }

        $articlePath = $link->getAttribute('href') ?? '';
        if ($articlePath === '') {
            return;
        }

        $articleUrl = urljoin(self::URI, $articlePath);

        $content = '';
        $imageUrl = $blogPost->querySelector('img')?->getAttribute('src') ?? '';
        if ($imageUrl !== '') {
            $content .= '<img src="' . e(urljoin($articleUrl, $imageUrl)) . '" alt="Article thumbnail" style="' . self::CSS['img'] . '" />';
        }

        $descriptionText = trim($blogPost->querySelector(self::DESCRIPTION_SELECTOR)->textContent ?? '');
        if ($descriptionText !== '') {
            if ($content !== '') {
                $content .= '<br />';
            }
            $content .= '<p>' . e($descriptionText) . '</p>';
        }

        $item = [
            'title' => trim($link->textContent ?? ''),
            'uri' => $articleUrl,
            'content' => $content,
            'uid' => $articleUrl,
        ];

        $timeNode = $blogPost->querySelector('time');
        $dateText = trim($timeNode?->getAttribute('datetime') ?? '');
        if ($dateText === '') {
            $dateText = trim($timeNode->textContent ?? '');
        }
        if ($dateText !== '') {
            $timestamp = strtotime($dateText);
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }
        }

        $authorText = trim($blogPost->querySelector(self::AUTHOR_SELECTOR)->textContent ?? '');
        if (preg_match('/Posted by\s+(.+)/i', $authorText, $matches) === 1) {
            $item['author'] = trim($matches[1]);
        }

        $this->items[] = $item;
    }
}
