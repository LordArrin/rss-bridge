<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function parseSrcset;
use function urljoin;

final class TagesspiegelBridge extends FeedExpander
{
    public const NAME = 'Tagesspiegel';
    public const URI = 'https://www.tagesspiegel.de/';
    public const DESCRIPTION = 'Returns the full articles instead of only the intro';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int DEFAULT_LIMIT = 5;
    private const string CONSENT_PLACEHOLDER = 'Empfohlener redaktioneller Inhalt';

    public const PARAMETERS = [
        '' => [
            'category' => [
                'name' => 'Category',
                'type' => 'list',
                'values' => [
                    'Startseite' => 'https://tagesspiegel.de/contentexport/feed',
                    'Plus' => 'https://tagesspiegel.de/contentexport/feed/plus/',
                    'Politik' => 'https://tagesspiegel.de/contentexport/feed/politik/',
                    'Internationales' => 'https://tagesspiegel.de/contentexport/feed/internationales/',
                    'Berlin' => 'https://tagesspiegel.de/contentexport/feed/berlin/',
                    'Berlin - Bezirke' => 'https://tagesspiegel.de/contentexport/feed/berlin/bezirke/',
                    'Berlin - Berliner Wirtschaft' => 'https://tagesspiegel.de/contentexport/feed/berlin/berliner-wirtschaft/',
                    'Berlin - Berliner Sport' => 'https://tagesspiegel.de/contentexport/feed/berlin/berliner_sport/',
                    'Berlin - Polizei & Justiz' => 'https://tagesspiegel.de/contentexport/feed/berlin/polizei-justiz/',
                    'Berlin - Stadtleben' => 'https://tagesspiegel.de/contentexport/feed/berlin/stadtleben/',
                    'Berlin - Schule' => 'https://tagesspiegel.de/contentexport/feed/berlin/schule/',
                    'Gesellschaft' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/',
                    'Gesellschaft - Liebe & Partnerschaft' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/liebe-partnerschaft/',
                    'Gesellschaft - Queer' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/queerspiegel/',
                    'Gesellschaft - Panorama' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/panorama/',
                    'Gesellschaft - Medien' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/medien/',
                    'Gesellschaft - Geschichte' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/geschichte/',
                    'Gesellschaft - Reise' => 'https://tagesspiegel.de/contentexport/feed/gesellschaft/reise/',
                    'Wirtschaft' => 'https://tagesspiegel.de/contentexport/feed/wirtschaft/',
                    'Wirtschaft - Immobilien' => 'https://tagesspiegel.de/contentexport/feed/wirtschaft/immobilien/',
                    'Wirtschaft - Jobs & Karriere' => 'https://tagesspiegel.de/contentexport/feed/wirtschaft/karriere/',
                    'Wirtschaft - Finanzen' => 'https://tagesspiegel.de/contentexport/feed/wirtschaft/finanzen/',
                    'Wirtschaft - Mobilität' => 'https://tagesspiegel.de/contentexport/feed/wirtschaft/mobilitaet/',
                    'Kultur' => 'https://tagesspiegel.de/contentexport/feed/kultur/',
                    'Kultur - Literatur' => 'https://tagesspiegel.de/contentexport/feed/kultur/literatur/',
                    'Kultur - Comics' => 'https://tagesspiegel.de/contentexport/feed/kultur/comics/',
                    'Kultur - Kino' => 'https://tagesspiegel.de/contentexport/feed/kultur/kino/',
                    'Kultur - Pop' => 'https://tagesspiegel.de/contentexport/feed/kultur/pop/',
                    'Kultur - Ausstellungen' => 'https://tagesspiegel.de/contentexport/feed/kultur/ausstellungen/',
                    'Kultur - Bühne' => 'https://tagesspiegel.de/contentexport/feed/kultur/buehne/',
                    'Wissen' => 'https://tagesspiegel.de/contentexport/feed/wissen/',
                    'Gesundheit' => 'https://tagesspiegel.de/contentexport/feed/gesundheit/',
                    'Sport' => 'https://tagesspiegel.de/contentexport/feed/sport/',
                    'Meinung' => 'https://tagesspiegel.de/contentexport/feed/meinung/',
                    'Meinung - Kolumnen' => 'https://tagesspiegel.de/contentexport/feed/meinung/kolumnen/',
                    'Meinung - Lesermeinung' => 'https://tagesspiegel.de/contentexport/feed/meinung/lesermeinung/',
                    'Potsdam' => 'https://tagesspiegel.de/contentexport/feed/potsdam/',
                    'Potsdam - Landeshauptstadt' => 'https://tagesspiegel.de/contentexport/feed/potsdam/landeshauptstadt/',
                    'Potsdam - Potsdam-Mittelmark' => 'https://tagesspiegel.de/contentexport/feed/potsdam/potsdam-mittelmark/',
                    'Potsdam - Brandenburg' => 'https://tagesspiegel.de/contentexport/feed/potsdam/brandenburg/',
                    'Potsdam - Kultur' => 'https://tagesspiegel.de/contentexport/feed/potsdam/potsdam-kultur/',
                    'Podcasts' => 'https://tagesspiegel.de/contentexport/feed/podcasts/',
                ],
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Specify number of full articles to return',
                'defaultValue' => self::DEFAULT_LIMIT,
            ],
        ],
    ];

    public function collectData(): void
    {
        $url = (string) $this->getInput('category');
        $limit = (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT);
        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        }

        // Saved category URLs still use tagesspiegel.de and a trailing slash.
        if ($url !== '') {
            $url = rtrim(str_replace('https://tagesspiegel.de/', self::URI, $url), '/');
        }

        $this->collectExpandableDatas($url, $limit);
    }

    protected function parseItem(array $item): array
    {
        $item['enclosures'] = [];

        $uri = (string) ($item['uri'] ?? '');
        if ($uri === '') {
            return $item;
        }

        $article = getSimpleHTMLDOM($uri);

        return $this->parseArticle($item, $article);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function parseArticle(array $item, \Dom\HTMLDocument $article): array
    {
        $categories = [];

        if ($article->querySelector('span[data-ob="plus"]') !== null) {
            $categories[] = 'Tagesspiegel Plus';
        }

        $breadcrumbs = $article->querySelector('ol[property="breadcrumb"]');
        if ($breadcrumbs !== null) {
            $names = [];
            foreach ($breadcrumbs->querySelectorAll('span[property="name"]') as $name) {
                $names[] = trim($name->textContent ?? '');
            }
            foreach (array_slice($names, 1, -1) as $name) {
                if ($name !== '') {
                    $categories[] = $name;
                }
            }
        }

        $homeLink = $article->querySelector('a[data-gtm-class="article-home-link"]');
        $tagContainer = $homeLink?->parentElement?->nextElementSibling;
        if ($tagContainer !== null) {
            foreach ($tagContainer->querySelectorAll('li') as $tag) {
                $name = trim($tag->textContent ?? '');
                if ($name !== '') {
                    $categories[] = $name;
                }
            }
        }

        $item['categories'] = $categories;

        $body = $article->querySelector('article');
        if ($body === null) {
            return $item;
        }

        foreach ($body->querySelectorAll('script, aside, nav, dl.debug-piano, .link--external svg, time, a[data-gtm-class="article-home-link"]') as $bad) {
            $bad->remove();
        }

        // Remove references to external content (requires javascript for consent)
        foreach ($body->querySelectorAll('p') as $par) {
            if (trim($par->textContent ?? '') === self::CONSENT_PLACEHOLDER) {
                $par->parentElement?->parentElement?->parentElement?->parentElement?->remove();
            }
        }

        $content = '';
        foreach ($body->querySelectorAll('h3, p, figure, blockquote') as $element) {
            foreach ($element->querySelectorAll('img, picture source') as $img) {
                $src = $img->getAttribute('src');
                if ($src !== null && $src !== '') {
                    $absoluteUrl = urljoin(self::URI, $src);
                    if ($absoluteUrl !== null && $absoluteUrl !== '') {
                        $img->setAttribute('src', $absoluteUrl);
                    }
                }

                $srcset = $img->getAttribute('srcset');
                if ($srcset !== null && $srcset !== '') {
                    $candidates = [];
                    foreach (parseSrcset($srcset) as $size => $candidateUrl) {
                        $absoluteUrl = urljoin(self::URI, $candidateUrl);
                        if ($absoluteUrl !== null && $absoluteUrl !== '') {
                            $candidates[] = $absoluteUrl . ' ' . $size;
                        }
                    }
                    if ($candidates !== []) {
                        $img->setAttribute('srcset', implode(', ', $candidates));
                    }
                }
            }

            // Skip paragraphs that are already included in their container element
            if ($element->localName === 'p' && in_array($element->parentElement?->localName, ['blockquote', 'figure'], true) === true) {
                continue;
            }

            $content .= $element->outerHTML;
        }

        if ($content !== '') {
            $item['content'] = $content;
        }

        return $item;
    }
}
