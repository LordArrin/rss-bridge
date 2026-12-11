<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function video_embed_iframe;

final class AzurLaneBridge extends FeedExpander
{
    public const NAME = 'Azur Lane News';
    public const URI = 'https://azurlane.yo-star.com/news/';
    public const DESCRIPTION = 'Latest news from Azur Lane official website';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string RSS_URL = 'https://azurlane.yo-star.com/news/feed/';
    private const int LIMIT_MAX = 10;
    private const string IMG_STYLE = 'display: block; float: none; clear: both; max-width: 1600px; width: auto; height: auto; margin: 16px 0 16px 0; padding: 0;';

    public const PARAMETERS = [
        '' => [
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => 10,
                'title' => 'Maximum number of items to return',
            ],
        ],
    ];

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? self::LIMIT_MAX);
        if ($limit <= 0) {
            $limit = self::LIMIT_MAX;
        }

        $this->collectExpandableDatas(self::RSS_URL, min($limit, self::LIMIT_MAX));
    }

    protected function parseItem(array $item): array
    {
        $content = $item['content'] ?? '';
        if (is_string($content) === true) {
            $item['content'] = $this->processContent($content);
        }

        return $item;
    }

    private function processContent(string $content): string
    {
        if ($content === '') {
            return '';
        }

        $fragment = parseHtmlFragment($content);
        $body = $fragment?->querySelector('body');
        if ($body === null) {
            return $content;
        }

        $this->replaceVideoEmbeds($body);
        $this->styleImages($body);
        $this->alignTextLeft($body);

        $wrapper = $body->firstElementChild;
        if ($wrapper !== null) {
            $wrapper->replaceWith(...iterator_to_array($wrapper->childNodes));
        }

        return $body->innerHTML;
    }

    private function replaceVideoEmbeds(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('iframe[src]') as $iframe) {
            $src = trim($iframe->getAttribute('src') ?? '');
            if ($src === '') {
                continue;
            }

            $player = video_embed_iframe($src);
            if ($player !== '') {
                $iframe->outerHTML = $player;
            }
        }
    }

    private function styleImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img') as $img) {
            $img->removeAttribute('width');
            $img->removeAttribute('height');
            $img->removeAttribute('align');
            $img->setAttribute('style', self::IMG_STYLE);
        }
    }

    private function alignTextLeft(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('p, div, h1, h2, h3, h4, h5, h6') as $element) {
            $style = $element->getAttribute('style') ?? '';
            $stripped = preg_replace('/text-align\s*:\s*center\s*;?/i', '', $style);
            if (is_string($stripped) === true) {
                $style = $stripped;
            }

            $style = rtrim(trim($style), ';');
            if (preg_match('/text-align\s*:/i', $style) !== 1) {
                $style = $style === '' ? 'text-align: left;' : $style . '; text-align: left;';
            }

            $element->setAttribute('style', $style);
        }
    }
}
