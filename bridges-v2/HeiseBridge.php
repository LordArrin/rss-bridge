<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function e;
use function urljoin;
use function video_embed_iframe;

final class HeiseBridge extends FeedExpander
{
    public const NAME = 'Heise Online';
    public const URI = 'https://www.heise.de/';
    public const DESCRIPTION = 'Returns the full articles instead of only the intro';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    public const CONFIGURATION = [
        'sessioncookie' => [
            'required' => false,
        ],
    ];

    public const PARAMETERS = [
        '' => [
            'category' => [
                'name' => 'Category',
                'type' => 'list',
                'values' => [
                    'heise online News' => self::URI . 'rss/heise-atom.xml',
                    'heise online IT' => self::URI . 'rss/heise-Rubrik-IT-atom.xml',
                    'heise online Wissen' => self::URI . 'rss/heise-Rubrik-Wissen-atom.xml',
                    'heise online Mobiles' => self::URI . 'rss/heise-Rubrik-Mobiles-atom.xml',
                    'heise online Entertainment' => self::URI . 'rss/heise-Rubrik-Entertainment-atom.xml',
                    'heise online Netzpolitik' => self::URI . 'rss/heise-Rubrik-Netzpolitik-atom.xml',
                    'heise online Wirtschaft' => self::URI . 'rss/heise-Rubrik-Wirtschaft-atom.xml',
                    'heise online Journal' => self::URI . 'rss/heise-Rubrik-Journal-atom.xml',
                    'heise online > Thema > Open Source' => self::URI . 'thema/Open-Source.xml',
                    'heise online > Thema > Raumfahrt' => self::URI . 'thema/Raumfahrt.xml',
                    'heise online Top-News' => self::URI . 'rss/heise-top-atom.xml',
                    'Alle Inhalte von heise+' => self::URI . 'rss/heiseplus-atom.xml',
                    'heise Autos News' => self::URI . 'autos/feed.xml',
                    'heise Developer - Neueste Meldungen' => self::URI . 'developer/feed.xml',
                    'Der Dotnet-Doktor' => self::URI . 'thema/Der-Dotnet-Doktor.xml',
                    'the next big thing' => self::URI . 'thema/the-next-big-thing.xml',
                    'Continuous Architecture' => self::URI . 'thema/Continuous-Architecture.xml',
                    'Der Pragmatische Architekt' => self::URI . 'thema/Der-Pragmatische-Architekt.xml',
                    'Modernes C++' => self::URI . 'thema/Modernes-Cplusplus.xml',
                    '"Ich roll\' dann mal aus"' => self::URI . 'thema/Ich-roll-dann-mal-aus.xml',
                    'Neuigkeiten von der Insel' => self::URI . 'thema/Neuigkeiten-von-der-Insel.xml',
                    'heise Foto' => self::URI . 'foto/feed.xml',
                    'heise Security' => self::URI . 'security/feed.xml',
                    'Security-Alert Meldungen' => self::URI . 'security/Alerts/feed.xml',
                    "c't-Themen" => self::URI . 'ct/feed.xml',
                    'Make - Neueste Meldungen' => self::URI . 'make/feed.xml',
                    'iX News' => self::URI . 'ix/feed.xml',
                    'Mac & i' => self::URI . 'mac-and-i/feed.xml',
                ],
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Specify number of full articles to return',
                'defaultValue' => 5,
            ],
            'sessioncookie' => [
                'name' => 'Session Cookie',
                'required' => false,
                'title' => 'If you have a heise+ subscription, enter your ssohls cookie here to get heise+ articles in full. Valid for about a year. Leave empty to use the server default from /config/.bridges.',
            ],
        ],
    ];

    private const int DEFAULT_LIMIT = 5;

    private const array DISCONTINUED_FEEDS = [
        self::URI . 'developer/rss/tales-from-the-web-side-blog-atom.xml' => 'Tales from the Web side',
        self::URI . 'developer/rss/colspan-dev-blog-atom.xml' => 'colspan',
        self::URI . 'developer/rss/well-organized-blog-atom.xml' => 'Well Organized',
        self::URI . 'developer/rss/von-menschen-und-maschinen-blog-atom.xml' => 'Von Menschen und Maschinen',
        self::URI . 'ct/blog/blog-atom.xml' => "c't-Blog",
        self::URI . 'ct/blog/blog-ctlabs-atom.xml' => "c't-Blog Labs",
        self::URI . 'ct/blog/blog-fgit-atom.xml' => "c't-Blog Fair & Green IT",
        self::URI . 'ct/blog/blog-rtfm-atom.xml' => "c't-Blog RTFM",
        self::URI . 'tr/rss/news-atom.xml' => 'MIT Technology Review',
        self::URI . 'tr/rss/blog-atom.xml' => 'MIT Technology Review Blog',
    ];

    private const array LEGACY_FEED_URLS = [
        self::URI . 'autos/rss/news-atom.xml' => self::URI . 'autos/feed.xml',
        self::URI . 'developer/rss/news-atom.xml' => self::URI . 'developer/feed.xml',
        self::URI . 'developer/rss/dotnet-doktor-blog-atom.xml' => self::URI . 'thema/Der-Dotnet-Doktor.xml',
        self::URI . 'developer/rss/next-big-thing-blog-atom.xml' => self::URI . 'thema/the-next-big-thing.xml',
        self::URI . 'developer/rss/continuous-architecture-blog-atom.xml' => self::URI . 'thema/Continuous-Architecture.xml',
        self::URI . 'developer/rss/der-pragmatische-architekt-blog-atom.xml' => self::URI . 'thema/Der-Pragmatische-Architekt.xml',
        self::URI . 'developer/rss/modernes-cplusplus-blog-atom.xml' => self::URI . 'thema/Modernes-Cplusplus.xml',
        self::URI . 'developer/rss/ich-roll-dann-mal-aus-atom.xml' => self::URI . 'thema/Ich-roll-dann-mal-aus.xml',
        self::URI . 'developer/rss/neuigkeiten-von-der-insel-blog-atom.xml' => self::URI . 'thema/Neuigkeiten-von-der-Insel.xml',
        self::URI . 'foto/rss/news-atom.xml' => self::URI . 'foto/feed.xml',
        self::URI . 'security/rss/news-atom.xml' => self::URI . 'security/feed.xml',
        self::URI . 'security/rss/alert-news-atom.xml' => self::URI . 'security/Alerts/feed.xml',
        self::URI . 'ct/rss/artikel-atom.xml' => self::URI . 'ct/feed.xml',
        self::URI . 'make/rss/hardware-hacks-atom.xml' => self::URI . 'make/feed.xml',
        self::URI . 'ix/rss/news-atom.xml' => self::URI . 'ix/feed.xml',
        self::URI . 'mac-and-i/news-atom.xml' => self::URI . 'mac-and-i/feed.xml',
    ];

    private const array SKIPPED_URLS = [
        self::URI . 'bestenlisten/testsieger/die-besten-saugroboter-im-test-aufzug-fuer-die-wischmopps-greifarm-fuer-socken/2dxtvlp',
        self::URI . 'bestenlisten/testsieger/top-10-der-beste-mini-pc-mit-windows-11-im-test-amd-ryzen-dominiert/6cybv8w',
        self::URI . 'bestenlisten/testsieger/top-10-der-beste-maehroboter-ohne-begrenzungskabel-mit-kamera-gps-oder-lidar/gb7xhbg',
    ];

    private const string REMOVE_SELECTOR = <<<'SELECTOR'
        figure.branding, figure.a-inline-image, a-ad, div.ho-text, a-img, .opt-in__title, .a-toc__list, a-collapse, .opt-in__description, .opt-in__footnote, .opt-in__bg-image, .notice-banner__text, .notice-banner__link, .ad, .ad--inread
        SELECTOR;

    private const string CONTENT_SELECTOR = 'p, h3, ul, ol, table, pre, noscript img, noscript iframe, a-bilderstrecke h2, a-bilderstrecke figure, a-bilderstrecke figcaption, figure figcaption.a-caption div.text, div.update-box__datetime';

    private const string MASTODON_STYLE = 'background: #FCF8FF; border-radius: 8px; border: 1px solid #C9C4DA; margin: 0; max-width: 540px; min-width: 270px; overflow: hidden; padding: 0;';

    public function setInput(array $input): void
    {
        $category = $input['category'] ?? '';
        if (is_string($category) === true && isset(self::DISCONTINUED_FEEDS[$category]) === true) {
            throwServerException(sprintf(
                'Heise no longer provides the "%s" feed. Please remove this subscription.',
                self::DISCONTINUED_FEEDS[$category]
            ));
        }

        if (is_string($category) === true && isset(self::LEGACY_FEED_URLS[$category]) === true) {
            $input['category'] = self::LEGACY_FEED_URLS[$category];
        }

        parent::setInput($input);
    }

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT);
        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        }

        $this->collectExpandableDatas((string) $this->getInput('category'), $limit);
    }

    protected function parseItem(array $item): array
    {
        $uri = explode('?', (string) ($item['uri'] ?? ''))[0];
        $item['uri'] = $uri;

        $host = parse_url($uri, PHP_URL_HOST);
        if (is_string($host) === false || in_array($host, ['www.heise.de', 'heise.de'], true) === false) {
            return $item;
        }

        if (in_array($uri, self::SKIPPED_URLS, true) === true) {
            $this->logger?->debug('heise: skip ' . $uri);
            return $item;
        }

        $cookie = $this->resolveSessionCookie();
        $title = (string) ($item['title'] ?? '');
        if ($cookie === '' && str_starts_with($title, 'heise+ |') === true) {
            $item['uri'] = 'https://archive.is/newest/' . $uri;
            return $item;
        }

        $articleUrl = $uri . '?seite=all';
        $headers = $cookie !== '' ? ['Cookie: ssohls=' . $cookie] : [];

        try {
            $article = getSimpleHTMLDOM($articleUrl, $headers);
        } catch (\Throwable $e) {
            $this->logger?->warning('heise: failed to fetch article ' . $articleUrl . ': ' . $e->getMessage());
            return $item;
        }

        $item['uri'] = $articleUrl;

        return $this->addArticleToItem($item, $article, $articleUrl);
    }

    private function resolveSessionCookie(): string
    {
        $input = $this->getInput('sessioncookie');
        if ($input !== null && $input !== '') {
            return (string) $input;
        }

        $option = $this->getOption('sessioncookie');
        if ($option !== null && $option !== '') {
            return (string) $option;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function addArticleToItem(array $item, \Dom\HTMLDocument $article, string $baseUrl): array
    {
        foreach ($article->querySelectorAll('a[href]') as $anchor) {
            $href = $anchor->getAttribute('href') ?? '';
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($baseUrl, $href));
            }
        }
        foreach ($article->querySelectorAll('img[src]') as $img) {
            $src = $img->getAttribute('src') ?? '';
            if ($src !== '') {
                $img->setAttribute('src', urljoin($baseUrl, $src));
            }
        }

        foreach ($article->querySelectorAll(self::REMOVE_SELECTOR) as $element) {
            $element->remove();
        }
        foreach ($article->querySelectorAll('img') as $img) {
            if (str_contains($img->getAttribute('alt') ?? '', 'l+f') === true) {
                $img->remove();
            }
        }

        $content = '';
        $header = $article->querySelector('header.a-article-header');
        if ($header !== null) {
            foreach ($header->querySelectorAll('p, figure img, noscript img') as $element) {
                $content .= $element->outerHTML;
            }

            $authors = [];
            foreach ($header->querySelectorAll('.creator__names .creator__name') as $author) {
                $name = trim($author->textContent ?? '');
                if ($name !== '') {
                    $authors[] = $name;
                }
            }
            if ($authors !== []) {
                $item['author'] = implode(', ', $authors);
            }
        }

        foreach ($article->querySelectorAll('div.video__yt-container') as $container) {
            $player = video_embed_iframe($this->videoUrl($container));
            if ($player === '') {
                continue;
            }
            if ($header !== null && $header->contains($container) === true) {
                $content .= $player;
            } else {
                $container->outerHTML = '<p>' . $player . '</p>';
            }
        }

        foreach ($article->querySelectorAll('figcaption p') as $paragraph) {
            $paragraph->replaceWith(...iterator_to_array($paragraph->childNodes));
        }

        foreach ($article->querySelectorAll('embetty-mastodon') as $post) {
            $status = trim($post->getAttribute('status') ?? '');
            if ($status === '') {
                continue;
            }
            $escaped = e($status);
            $post->innerHTML = '<blockquote class="mastodon-embed" style="' . self::MASTODON_STYLE . '"><a href="' . $escaped . '" target="_blank">Embedded Mastodon post: ' . $escaped . '</a></blockquote>';
        }

        $categories = [];
        foreach ($article->querySelectorAll('.article-footer__topics ul.topics li.topics__item a-topic a') as $category) {
            $name = trim($category->textContent ?? '');
            if ($name !== '') {
                $categories[] = $name;
            }
        }
        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        $body = $article->querySelector('.article-content');
        if ($body !== null) {
            foreach ($body->querySelectorAll(self::CONTENT_SELECTOR) as $element) {
                $content .= $element->outerHTML;
            }
        }

        if ($content !== '') {
            $item['content'] = $content;
        }

        return $item;
    }

    private function videoUrl(\Dom\Element $container): string
    {
        $href = $container->querySelector('a[href]')?->getAttribute('href') ?? '';
        if ($href !== '') {
            return $href;
        }

        return $container->querySelector('iframe[src]')?->getAttribute('src') ?? '';
    }
}
