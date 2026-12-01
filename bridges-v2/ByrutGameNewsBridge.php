<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function strip_invisible_unicode;
use function truncate;
use function urljoin;

final class ByrutGameNewsBridge extends BridgeAbstract
{
    public const NAME = 'ByRutor';
    public const URI = 'https://byrutgame.org/';
    public const DESCRIPTION = 'Returns the news from widget on ByrutGame.org';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    private const string FEED_ENDPOINT = 'engine/ajax/controller.php?mod=newsfeed&action=feed';

    private const int ITEM_LIMIT = 20;

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'quote' => 'margin:12px 0; padding:8px 12px; border-left:4px solid #fdda60; background:rgba(154,103,0,0.08);',
        'p' => 'margin:8px 0; text-align:left;',
        'img' => 'display:block; float:none; clear:both; max-width:100%; height:auto; margin:12px 0;',
    ];

    public const PARAMETERS = [
        '' => [
            'rubric' => [
                'name' => 'Rubric',
                'type' => 'list',
                'values' => [
                    'All' => '',
                    '#news' => 'news',
                    '#denuvo_cracked' => 'denuvo_cracked',
                    '#denuvo_removed' => 'denuvo_removed',
                    '#update' => 'update',
                    '#release' => 'release',
                ],
                'defaultValue' => '',
            ],
        ],
    ];

    public function collectData(): void
    {
        $rubric = (string) $this->getInput('rubric');

        $body = getContents(self::URI . self::FEED_ENDPOINT, ['Referer: ' . self::URI]);

        try {
            $data = Json::decode($body);
        } catch (\JsonException $e) {
            throwServerException('ByrutGame newsfeed returned invalid JSON: ' . $e->getMessage());
        }

        if (
            is_array($data) === false
            || ($data['ok'] ?? false) !== true
            || isset($data['html']) === false
            || is_string($data['html']) === false
            || $data['html'] === ''
        ) {
            throwServerException('ByrutGame newsfeed returned an unexpected response');
        }

        $fragment = parseHtmlFragment($data['html']);
        if ($fragment === null) {
            throwServerException('Failed to parse ByrutGame newsfeed HTML');
        }

        $articles = $fragment->querySelectorAll('article.nf-full');
        if ($articles->length === 0) {
            throwServerException('No news articles found. The widget layout may have changed.');
        }

        foreach ($articles as $article) {
            if (count($this->items) >= self::ITEM_LIMIT) {
                break;
            }

            $articleRubric = $article->getAttribute('data-nf-rubric') ?? '';
            if ($rubric !== '' && $articleRubric !== $rubric) {
                continue;
            }

            $item = $this->parseArticle($fragment, $article, $articleRubric);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwClientException('No news found for the selected rubric.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseArticle(\Dom\HTMLDocument $document, \Dom\Element $article, string $rubric): ?array
    {
        $body = $article->querySelector('.nf-full__body');
        if ($body === null) {
            return null;
        }

        $title = '';
        foreach ($body->childNodes as $child) {
            if ($child instanceof \Dom\Element === true && $child->localName === 'p') {
                $title = strip_invisible_unicode(trim($child->textContent ?? ''));
                $child->remove();
                break;
            }
        }

        if ($title === '') {
            $title = truncate(strip_invisible_unicode(trim($body->textContent ?? '')), 150);
        }
        if ($title === '') {
            return null;
        }

        foreach ($body->querySelectorAll('div.nf-quote') as $quote) {
            $blockquote = $document->createElement('blockquote');
            $blockquote->setAttribute('style', self::CSS['quote']);

            while ($quote->firstChild !== null) {
                $child = $quote->firstChild;
                if ($child instanceof \Dom\Element === true && $child->classList->contains('nf-quote__clip') === true) {
                    while ($child->firstChild !== null) {
                        $blockquote->append($child->firstChild);
                    }
                    $child->remove();
                    continue;
                }
                $blockquote->append($child);
            }

            $quote->replaceWith($blockquote);
        }

        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href !== '') {
                $link->setAttribute('href', urljoin(self::URI, $href));
            }
            $link->setAttribute('rel', 'noopener');
        }

        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '') {
                $img->setAttribute('src', urljoin(self::URI, $src));
            }
            $img->removeAttribute('width');
            $img->removeAttribute('height');
            $img->setAttribute('style', self::CSS['img']);
            $img->setAttribute('loading', 'lazy');
        }

        foreach ($body->querySelectorAll('*') as $element) {
            $element->removeAttribute('class');
            $element->removeAttribute('id');
            if ($element->localName === 'p') {
                $element->setAttribute('style', self::CSS['p']);
            }
        }

        $content = '<div style="' . self::CSS['wrapper'] . '">' . break_annoying_html_tags($body->innerHTML) . '</div>';

        $id = $article->getAttribute('data-nf-id') ?? '';

        $item = [
            'title' => $title,
            'uri' => self::URI . '#newsfeed-block',
            'content' => $content,
            'uid' => $id !== '' ? 'byrutgame-news-' . $id : $title,
        ];

        if ($rubric !== '') {
            $item['categories'] = [$rubric];
        }

        $ts = $article->querySelector('.nf-date')?->getAttribute('data-ts');
        if ($ts !== null && ctype_digit($ts) === true) {
            $item['timestamp'] = (int) $ts;
        }

        return $item;
    }
}
