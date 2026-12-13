<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function urljoin;

final class GolemBridge extends FeedExpander
{
    public const NAME = 'Golem';
    public const URI = 'https://www.golem.de/';
    public const DESCRIPTION = 'Returns the full articles instead of only the intro';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    public const PARAMETERS = [
        '' => [
            'category' => [
                'name' => 'Category',
                'type' => 'list',
                'values' => [
                    'Alle News'
                    => 'https://rss.golem.de/rss.php?feed=ATOM1.0',
                    'Audio/Video'
                    => 'https://rss.golem.de/rss.php?ms=audio-video&feed=ATOM1.0',
                    'Auto'
                    => 'https://rss.golem.de/rss.php?ms=auto&feed=ATOM1.0',
                    'Foto'
                    => 'https://rss.golem.de/rss.php?ms=foto&feed=ATOM1.0',
                    'Games'
                    => 'https://rss.golem.de/rss.php?ms=games&feed=ATOM1.0',
                    'Handy'
                    => 'https://rss.golem.de/rss.php?ms=handy&feed=ATOM1.0',
                    'Internet'
                    => 'https://rss.golem.de/rss.php?ms=internet&feed=ATOM1.0',
                    'Mobil'
                    => 'https://rss.golem.de/rss.php?ms=mobil&feed=ATOM1.0',
                    'Open Source'
                    => 'https://rss.golem.de/rss.php?ms=open-source&feed=ATOM1.0',
                    'Politik/Recht'
                    => 'https://rss.golem.de/rss.php?ms=politik-recht&feed=ATOM1.0',
                    'Security'
                    => 'https://rss.golem.de/rss.php?ms=security&feed=ATOM1.0',
                    'Desktop-Applikationen'
                    => 'https://rss.golem.de/rss.php?ms=desktop-applikationen&feed=ATOM1.0',
                    'Software-Entwicklung'
                    => 'https://rss.golem.de/rss.php?ms=softwareentwicklung&feed=ATOM1.0',
                    'Wirtschaft'
                    => 'https://rss.golem.de/rss.php?ms=wirtschaft&feed=ATOM1.0',
                    'Wissenschaft'
                    => 'https://rss.golem.de/rss.php?ms=wissenschaft&feed=ATOM1.0',
                ],
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Specify number of full articles to return',
                'defaultValue' => 5,
            ],
            'urlfilter' => [
                'name' => 'Exclude URLs containing',
                'type' => 'text',
                'required' => false,
                'title' => 'String to filter out articles based on their URL (e.g. exclude ads)',
                'defaultValue' => '/anzeige-',
            ],
        ],
    ];

    public const LIMIT = 5;
    public const array HEADERS = ['Cookie: golem_consent20=simple|261101;'];

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? static::LIMIT);
        if ($limit === 0) {
            $limit = static::LIMIT;
        }

        $category = (string) $this->getInput('category');
        if ($category === '') {
            $category = 'https://rss.golem.de/rss.php?feed=ATOM1.0';
        }

        $this->collectExpandableDatas($category, $limit);
    }

    protected function parseItem(array $item): array
    {
        $item['content'] ??= '';
        $uri = $item['uri'];
        $urlFilter = (string) $this->getInput('urlfilter');

        $urls = [];

        while ($uri !== null) {
            if (isset($urls[$uri]) === true) {
                break;
            }

            if ($urlFilter !== '' && str_contains($uri, $urlFilter) === true) {
                return [];
            }

            $urls[$uri] = true;

            $html = getContents($uri, static::HEADERS);
            try {
                $articlePage = parseHtmlDocument($html);
            } catch (\Throwable) {
                break;
            }

            $this->convertRelativeToAbsoluteLinks($articlePage, $uri);

            $twitterUrl = $articlePage->querySelector('head meta[name="twitter:url"]');
            if ($twitterUrl !== null) {
                $item['uri'] = $twitterUrl->getAttribute('content') ?? $uri;
            }

            if (array_key_exists('categories', $item) === false) {
                $categories = $articlePage->querySelectorAll('div.go-tag-list__tags a.go-tag');
                $trimmedCategories = [];
                foreach ($categories as $category) {
                    $trimmedCategories[] = trim(html_entity_decode($category->textContent ?? ''));
                }
                if ($trimmedCategories !== []) {
                    $item['categories'] = array_unique($trimmedCategories);
                }
            }

            $nextUri = $articlePage->querySelector('li.go-pagination__item--next a');
            if ($nextUri !== null) {
                $uri = $nextUri->getAttribute('href');
            } else {
                $uri = null;
            }

            $item['content'] .= $this->extractContent($articlePage, $item['content']);
        }

        return $item;
    }

    private function extractContent(\Dom\HTMLDocument $page, string $prevContent): string
    {
        $item = '';

        $articleNode = $page->querySelector('article');
        if ($articleNode === null) {
            return '';
        }

        $articleHtml = $articleNode->outerHTML;

        try {
            $dom = parseHtmlDocument('<div>' . $articleHtml . '</div>');
        } catch (\Throwable) {
            return '';
        }

        $wrapper = $dom->querySelector('div');
        if ($wrapper === null) {
            return '';
        }

        $embedSrcs = [];
        foreach ($page->querySelectorAll('script') as $script) {
            $scriptContent = $script->textContent ?? '';
            if (preg_match_all('/type:\s*\"Embed(.*)urlPrivacy:/U', $scriptContent, $embeds) === 1) {
                foreach ($embeds[1] as $embed) {
                    if (preg_match('/src:\s*\"([^\"]+)\"/', $embed, $src) === 1) {
                        $embedSrcs[] = $src[1];
                    }
                }
            }
        }

        $placeholders = $wrapper->querySelectorAll('.go-embed-container');
        $placeholdersArray = iterator_to_array($placeholders);

        foreach (range(0, count($placeholdersArray) - 1) as $i) {
            if (array_key_exists($i, $embedSrcs) === true) {
                $src = $embedSrcs[$i];
                if (preg_match('/youtube(-nocookie)?\.com/', $src, $match) === 1) {
                    $placeholdersArray[$i]->innerHTML = handleYoutube($src);
                }
            }
        }

        foreach ($wrapper->querySelectorAll('.gvideofig') as $embedContent) {
            $id = $embedContent->getAttribute('id');
            if ($id !== null && preg_match('/gvideo_(.*)/', $id, $videoId) === 1) {
                $videoHtml = <<<EOT
                    <video class="rmp-object-fit-contain rmp-video" x-webkit-airplay="allow" controlslist="nodownload" tabindex="-1"
                    preload="metadata" src="https://video.golem.de/download/{$videoId[1]}"></video>
                EOT;
                $embedContent->innerHTML .= $videoHtml;
            }
        }

        $badSelectors = [
            '#job-market',
            '#seminars',
            '.gbox_affiliate',
            '.go-ad-slot',
            '.go-affiliate-disclosure__trigger',
            '.go-alink-list',
            '.go-article-header__kicker',
            '.go-article-header__series',
            '.go-article-header__title',
            '.go-button-bar',
            '.go-disclaimer',
            '.go-disclaimer--muted',
            '.go-gallery [data-active="false"]',
            '.go-index',
            '.go-info-box-container',
            '.go-label--sponsored',
            '.go-media__affiliate-img',
            '.go-media__credit',
            '.go-pagination__list',
            '.go-paywall',
            '.go-teaser-block',
            '.go-vh',
            'div.toc',
            'div[id*="adtile"]',
            'figcaption',
            'iframe',
            'svg.lucide-icon',
            '.go-external-link__icon',
            '.go-external-link svg',
        ];

        foreach ($badSelectors as $selector) {
            foreach ($wrapper->querySelectorAll($selector) as $bad) {
                $bad->remove();
            }
        }

        $firstHeader = $page->querySelector('.table-jtoc td');
        $firstHeaderText = null;
        if ($firstHeader !== null) {
            $titleAttr = $firstHeader->getAttribute('title');
            if ($titleAttr !== null) {
                $firstHeaderText = html_entity_decode($titleAttr);
            }
        }

        $multipageHeader = $wrapper->querySelector('header.paged-cluster-header h1');
        if ($multipageHeader !== null && $multipageHeader->textContent !== $firstHeaderText) {
            $item .= $dom->saveHtml($multipageHeader);
        }

        $header = $wrapper->querySelector('header');
        if ($header !== null) {
            foreach ($header->querySelectorAll('p, figure') as $element) {
                $item .= $dom->saveHtml($element);
            }
        }

        $contentSelectors = [
            'div.go-article-header__intro',
            'p',
            'h1',
            'h2',
            'h3',
            'pre',
            'ul',
            'ol',
            '.go-media img[src*="."]',
            'table',
            'iframe',
            'video',
            'img',
        ];

        $selectorString = implode(', ', $contentSelectors);

        foreach ($wrapper->querySelectorAll($selectorString) as $element) {
            $elementHtml = $dom->saveHtml($element);
            if (str_contains($prevContent, $elementHtml) === false) {
                $item .= $elementHtml;
            }
        }

        return $item;
    }

    private function convertRelativeToAbsoluteLinks(\Dom\HTMLDocument $dom, string $baseUrl): void
    {
        foreach ($dom->querySelectorAll('img') as $image) {
            $src = $image->getAttribute('src');
            if ($src !== null && $src !== '') {
                $absoluteUrl = urljoin($baseUrl, $src);
                if ($absoluteUrl !== null && $absoluteUrl !== '') {
                    $image->setAttribute('src', $absoluteUrl);
                }
            }
        }

        foreach ($dom->querySelectorAll('a') as $anchor) {
            $href = $anchor->getAttribute('href');
            if ($href !== null && $href !== '') {
                $absoluteUrl = urljoin($baseUrl, $href);
                if ($absoluteUrl !== null && $absoluteUrl !== '') {
                    $anchor->setAttribute('href', $absoluteUrl);
                }
            }
        }
    }
}
