<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class AlpineReleasesBridge extends BridgeAbstract
{
    public const NAME = 'Alpine Releases';
    public const URI = 'https://alpinelinux.org/';
    public const DESCRIPTION = 'Alpine Linux releases with branch info';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const string VERSION_CAPTURE_PATTERN = '/(\d+\.\d+(?:\.\d+)?)/';
    private const string RELEASE_WORD_PATTERN = '/\brelease(?:d|s)?\b/i';

    private const array CSS = [
        'table' => 'border-collapse:collapse; margin:8px 0; font-size:95%;',
        'cell' => 'border:1px solid #ccc; padding:4px 6px; text-align:left;',
    ];

    public function collectData(): void
    {
        $branches = $this->getBranchesInfo();

        $feedXml = getContents(self::URI . 'atom.xml');
        if ($feedXml === '') {
            throwServerException('Failed to fetch Atom feed');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = \Dom\XMLDocument::createFromString($feedXml, LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (\Throwable $e) {
            throwServerException('Failed to parse Atom feed: ' . $e->getMessage());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        foreach ($xml->querySelectorAll('entry') as $entry) {
            $titleEl = $entry->querySelector('title');
            $title = $titleEl !== null ? trim($titleEl->textContent ?? '') : '';
            if ($title === '') {
                continue;
            }

            if (
                preg_match('/alpine/i', $title) !== 1
                || preg_match(self::VERSION_CAPTURE_PATTERN, $title) !== 1
                || preg_match(self::RELEASE_WORD_PATTERN, $title) !== 1
            ) {
                continue;
            }

            preg_match_all(self::VERSION_CAPTURE_PATTERN, $title, $matches);
            $versions = $matches[1] ?? [];

            $linkEl = $entry->querySelector('link');
            $uri = $linkEl !== null ? trim($linkEl->getAttribute('href') ?? '') : '';

            $idEl = $entry->querySelector('id');
            $uid = $idEl !== null ? trim($idEl->textContent ?? '') : '';
            if ($uid === '') {
                $uid = $uri !== '' ? $uri : $title;
            }

            $contentEl = $entry->querySelector('content');
            $summaryEl = $entry->querySelector('summary');
            $rawContent = $contentEl !== null ? ($contentEl->textContent ?? '') : ($summaryEl !== null ? ($summaryEl->textContent ?? '') : '');
            $content = $this->renderContent(trim($rawContent), $title);

            $branchesMeta = $this->buildBranchesMeta($versions, $branches);
            if ($branchesMeta !== '') {
                $content = $branchesMeta . ($content !== '' ? '<br>' . $content : '');
            }

            $item = [
                'title' => $title,
                'uri' => $uri,
                'uid' => $uid,
                'content' => $content !== '' ? $content : e($title),
            ];

            $updatedEl = $entry->querySelector('updated');
            if ($updatedEl !== null) {
                $parsed = strtotime(trim($updatedEl->textContent ?? ''));
                if ($parsed !== false && $parsed > 0) {
                    $item['timestamp'] = $parsed;
                }
            }

            $authorNameEl = $entry->querySelector('author name');
            $author = $authorNameEl !== null ? trim($authorNameEl->textContent ?? '') : '';
            if ($author !== '') {
                $item['author'] = $author;
            }

            $this->items[] = $item;
        }

        usort($this->items, static fn(array $a, array $b): int => (int) ($b['timestamp'] ?? 0) <=> (int) ($a['timestamp'] ?? 0));
    }

    private function renderContent(string $html, string $title): string
    {
        if ($html === '') {
            return '';
        }

        $body = parseHtmlFragment($html)?->querySelector('body');
        if ($body === null) {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', $body->textContent ?? '');
        $plain = trim(is_string($collapsed) === true ? $collapsed : ($body->textContent ?? ''));
        if ($plain === '' || $plain === $title) {
            return '';
        }

        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href !== '') {
                $link->setAttribute('href', urljoin(self::URI, $href));
            }
        }

        foreach ($body->querySelectorAll('img[src]') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '') {
                $img->setAttribute('src', urljoin(self::URI, $src));
            }
        }

        return break_annoying_html_tags($body->innerHTML);
    }

    /**
     * @return array<string, array{branchName: string, branchDate: string, endOfSupport: string}>
     */
    private function getBranchesInfo(): array
    {
        $html = getContents(self::URI . 'releases/');
        if ($html === '') {
            return [];
        }

        $branches = [];

        foreach (parseHtmlDocument($html)->querySelectorAll('table tr') as $row) {
            $cells = $row->querySelectorAll('td');
            if ($cells->length < 5) {
                continue;
            }

            $texts = [];
            foreach ($cells as $cell) {
                $texts[] = $this->cleanText(trim($cell->textContent ?? ''));
            }

            $branchName = $texts[0] ?? '';
            if (str_starts_with($branchName, 'v') === true) {
                $branchName = substr($branchName, 1);
            }

            preg_match_all(self::VERSION_CAPTURE_PATTERN, $texts[3] ?? '', $matches);

            foreach ($matches[1] ?? [] as $version) {
                $branches[$version] = [
                    'branchName' => $branchName,
                    'branchDate' => $texts[1] ?? '',
                    'endOfSupport' => $texts[4] ?? '',
                ];
            }
        }

        return $branches;
    }

    private function cleanText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $bullets = ["\xE2\x80\xA2", "\xC2\xB7", "\xE2\x97\x8F", "\xE2\x97\x8B", "\xE2\x97\xA6", "\xE2\xA6\xBF"];
        $text = str_replace($bullets, ' ', $text);
        $collapsed = preg_replace('/\s+/u', ' ', $text);

        return trim(is_string($collapsed) === true ? $collapsed : $text);
    }

    /**
     * @param list<string> $versions
     * @param array<string, array{branchName: string, branchDate: string, endOfSupport: string}> $branches
     */
    private function buildBranchesMeta(array $versions, array $branches): string
    {
        if ($versions === []) {
            return '';
        }

        usort($versions, static fn(string $a, string $b): int => version_compare($b, $a));

        $rows = '';
        foreach ($versions as $version) {
            if (isset($branches[$version]) === false) {
                continue;
            }

            $info = $branches[$version];

            $rows .= '<tr>';
            $rows .= '<td style="' . self::CSS['cell'] . '"><b>' . e($version) . '</b></td>';
            $rows .= '<td style="' . self::CSS['cell'] . '">' . e($info['branchName']) . '</td>';
            $rows .= '<td style="' . self::CSS['cell'] . '">' . e($info['branchDate']) . '</td>';
            $rows .= '<td style="' . self::CSS['cell'] . '">' . e($info['endOfSupport']) . '</td>';
            $rows .= '</tr>';
        }

        if ($rows === '') {
            return '';
        }

        $head = '<thead><tr>';
        $head .= '<th style="' . self::CSS['cell'] . '">Version</th>';
        $head .= '<th style="' . self::CSS['cell'] . '">Branch</th>';
        $head .= '<th style="' . self::CSS['cell'] . '">Branch date</th>';
        $head .= '<th style="' . self::CSS['cell'] . '">End of support</th>';
        $head .= '</tr></thead>';

        return '<table style="' . self::CSS['table'] . '">' . $head . '<tbody>' . $rows . '</tbody></table>';
    }
}
