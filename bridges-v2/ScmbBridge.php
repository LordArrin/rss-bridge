<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function urljoin;

final class ScmbBridge extends BridgeAbstract
{
    public const NAME = 'Se Coucher Moins Bete';
    public const URI = 'https://secouchermoinsbete.fr';
    public const DESCRIPTION = 'Returns the newest anecdotes';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 21600;

    public function collectData(): void
    {
        $html = $this->fetchHtml(self::URI);

        foreach ($html->querySelectorAll('.premium-needed, .item-content > h2, span.read-more') as $junk) {
            $junk->remove();
        }

        foreach ($html->querySelectorAll('article') as $article) {
            $summaryLink = $article->querySelector('p.summary a');
            $titleLink = $article->querySelector('header h1 a');
            $timeNode = $article->querySelector('time');
            if ($summaryLink === null || $titleLink === null || $timeNode === null) {
                continue;
            }

            $href = trim($summaryLink->getAttribute('href') ?? '');
            if ($href === '') {
                continue;
            }
            $uri = urljoin(self::URI, $href);

            $title = trim($titleLink->textContent ?? '');
            $content = trim($summaryLink->innerHTML);
            if ($title === '' || $content === '') {
                continue;
            }

            $timestamp = $this->parseDate(trim($timeNode->getAttribute('datetime') ?? ''));
            if ($timestamp === null) {
                continue;
            }

            $this->items[] = [
                'title' => $title,
                'uri' => $uri,
                'timestamp' => $timestamp,
                'content' => $content,
                'uid' => $uri,
            ];
        }

        if ($this->items === []) {
            throwServerException('No anecdotes found');
        }
    }

    private function parseDate(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('Europe/Paris'));
            if ($parsed !== false) {
                return $parsed->getTimestamp();
            }
        }

        return null;
    }

    private function fetchHtml(string $url): \Dom\HTMLDocument
    {
        $html = getContents($url);
        if ($html === '') {
            throwServerException('Failed to fetch ' . $url);
        }

        return parseHtmlDocument($html);
    }
}
