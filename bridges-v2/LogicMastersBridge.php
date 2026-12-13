<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class LogicMastersBridge extends BridgeAbstract
{
    public const NAME = 'Logic Masters Deutschland e.V.';
    public const URI = 'https://logic-masters.de/';
    public const DESCRIPTION = 'Aktuelles';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public function collectData(): void
    {
        $dom = $this->fetchHtml(self::URI);

        foreach ($dom->querySelectorAll('div.aktuelles_eintrag') as $node) {
            $title = trim($node->querySelector('div.aktuelles_titel')->textContent ?? '');
            if ($title === '') {
                $title = 'Untitled';
            }

            $dateText = trim($node->querySelector('div.aktuelles_datum')->textContent ?? '');
            $timestamp = $dateText !== '' ? $this->parseDate($dateText) : null;

            $content = '';
            foreach ($node->querySelectorAll('p') as $paragraph) {
                $this->absolutizeUrls($paragraph);
                if ($paragraph->innerHTML !== '') {
                    $content .= '<p>' . $paragraph->innerHTML . '</p>';
                }
            }

            if ($content === '') {
                $content = '<p>' . e($title) . '</p>';
            }

            $feedItem = [
                'title' => $title,
                'uri' => self::URI,
                'content' => break_annoying_html_tags($content),
                'uid' => $title . '|' . $dateText,
            ];

            if ($timestamp !== null) {
                $feedItem['timestamp'] = $timestamp;
            }

            $this->items[] = $feedItem;
        }

        if ($this->items === []) {
            throwServerException('No news items found');
        }
    }

    private function absolutizeUrls(\Dom\Element $root): void
    {
        foreach ($root->querySelectorAll('[href], [src]') as $element) {
            foreach (['href', 'src'] as $attribute) {
                $value = $element->getAttribute($attribute) ?? '';
                if ($value !== '') {
                    $element->setAttribute($attribute, urljoin(self::URI, $value));
                }
            }
        }
    }

    private function parseDate(string $dateString): ?int
    {
        $clean = trim($dateString);
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        if (preg_match('/^(\d{1,2})\.\s*(\p{L}+)\s+(\d{4})$/u', $clean, $m) !== 1) {
            return null;
        }

        $month = match (mb_strtolower($m[2], 'UTF-8')) {
            'januar', 'jänner' => 1,
            'februar', 'feber' => 2,
            'märz', 'maerz' => 3,
            'april' => 4,
            'mai' => 5,
            'juni' => 6,
            'juli' => 7,
            'august' => 8,
            'september' => 9,
            'oktober' => 10,
            'november' => 11,
            'dezember' => 12,
            default => 0,
        };

        if ($month === 0) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(
            'Y-n-j H:i:s',
            sprintf('%04d-%d-%d 00:00:00', (int) $m[3], $month, (int) $m[1]),
            new \DateTimeZone('Europe/Berlin')
        );

        return $date === false ? null : $date->getTimestamp();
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
