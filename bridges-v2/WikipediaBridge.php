<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class WikipediaBridge extends BridgeAbstract
{
    public const NAME = 'Wikipedia today';
    public const URI = 'https://www.wikipedia.org/';
    public const DESCRIPTION = 'Returns articles for a language of your choice';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 10800;

    private const string CONTEXT_TFA = 'Today\'s featured article';
    private const string CONTEXT_DYK = 'Did you know…';
    private const string CONTEXT_ITD = 'In this day';

    private const array LANGUAGE_PARAMETER = [
        'name' => 'Language',
        'type' => 'list',
        'title' => 'Select your language',
        'values' => [
            'English' => 'en',
            'Русский' => 'ru',
            'Deutsch' => 'de',
            'Français' => 'fr',
            'Nederlands' => 'nl',
            'Esperanto' => 'eo',
        ],
        'defaultValue' => 'en',
    ];

    private const array FULL_PARAMETER = [
        'name' => 'Load full article',
        'type' => 'checkbox',
        'title' => 'Activate to always load the full article',
        'defaultValue' => false,
    ];

    public const PARAMETERS = [
        self::CONTEXT_TFA => [
            'language' => self::LANGUAGE_PARAMETER,
            'fullarticle' => self::FULL_PARAMETER,
        ],
        self::CONTEXT_DYK => [
            'language' => self::LANGUAGE_PARAMETER,
            'fullarticle' => self::FULL_PARAMETER,
        ],
        self::CONTEXT_ITD => [
            'language' => self::LANGUAGE_PARAMETER,
        ],
    ];

    private const int ARTICLE_CACHE_TTL = 86400;

    private const array MAIN_PAGES = [
        'en' => 'Main_Page',
        'ru' => 'Заглавная_страница',
        'de' => 'Wikipedia:Hauptseite',
        'fr' => 'Wikipédia:Accueil_principal',
        'nl' => 'Hoofdpagina',
        'eo' => 'Vikipedio:Ĉefpaĝo',
    ];

    private const array FRENCH_HEADINGS = [
        'tfa' => 'article labellisé',
        'dyk' => 'le saviez-vous',
        'itd' => 'éphéméride',
    ];

    private const array KEEP_ATTRIBUTES = ['href', 'src', 'alt', 'title', 'colspan', 'rowspan', 'style', 'loading'];

    private const array SIZE_ATTRIBUTES = ['width', 'height', 'srcset', 'sizes', 'align', 'valign', 'bgcolor'];

    private const array DROP_SELECTORS = [
        'script', 'style', 'link', 'meta',
        '.mw-indicators', '.mw-indicator', '.mw-editsection', 'sup.reference',
        '.noprint', '.nomobile', '.printfooter', '.catlinks',
        '.navbox', '.navbox-container', '.vertical-navbox', '.sidebar', '.metadata', '.ambox', '.sistersitebox',
        '.hatnote', '.shortdescription', '.mw-empty-elt', '.mw-jump-link', '.authority-control',
        '.reflist', '.references', '.mw-references-wrap', '#toc', '.toc', '.infobox',
        '.hlist', '.liste-horizontale', '.accueil_2017_pied', '.main-footer',
        '.hauptseite-mehr', '.breadcrumb-nav-container',
        '.tfa-recent', '.tfa-footer', '.dyk-footer', '.itn-footer', '.otd-footer',
    ];

    private const array MEDIA_SELECTORS = ['figure', 'picture', 'img', 'figcaption', '.thumb', '.thumbcaption'];

    private const array SPACER_TAGS = ['p', 'div', 'span', 'li', 'dd', 'dt', 'a'];

    private const array STOP_SECTIONS = [
        'См. также', 'See also', 'Voir aussi', 'Siehe auch', 'Zie ook', 'Vidu ankaŭ',
        'Примечания', 'Notes', 'Notes et références', 'Einzelnachweise', 'Noten', 'Referenties', 'Notoj',
        'Литература', 'References', 'Bibliographie', 'Literatur', 'Literatuur', 'Bibliografio',
        'Ссылки', 'External links', 'Liens externes', 'Weblinks', 'Externe links', 'Eksteraj ligiloj',
        'Навигационные шаблоны', 'Navigation',
    ];

    private const array CSS = [
        'img' => 'display:block; float:none; clear:both; width:auto; max-width:100%; height:auto; margin:12px 0;',
        'imglink' => 'display:block; float:none; clear:both;',
        'figure' => 'display:block; float:none; clear:both; width:auto; max-width:100%; margin:12px 0; text-align:left;',
        'caption' => 'display:block; float:none; clear:both; font-size:12px; color:#888; margin:4px 0; text-align:left;',
        'ul' => 'display:block; float:none; clear:both; list-style-type:disc; margin:12px 0; padding-left:24px;',
        'ol' => 'display:block; float:none; clear:both; list-style-type:decimal; margin:12px 0; padding-left:24px;',
        'li' => 'display:list-item; margin:4px 0; text-align:left;',
        'p' => 'margin:8px 0; text-align:left;',
        'plain' => 'display:block; float:none; clear:both; margin:0; text-align:left;',
        'quote' => 'display:block; float:none; clear:both; width:auto; max-width:100%; background:none; color:inherit; border-left:4px solid #ccc; margin:12px 0; padding:4px 12px;',
        'table' => 'border-collapse:collapse; width:auto; max-width:100%; font-size:95%; margin:12px 0;',
        'cell' => 'border:1px solid #ccc; padding:4px 6px; vertical-align:top;',
        'heading' => 'margin:16px 0 8px 0; text-align:left;',
    ];

    public function getName(): string
    {
        $label = match ($this->subject()) {
            'dyk' => 'Did you know?',
            'itd' => 'In this day',
            default => 'Today\'s featured article',
        };

        return $label . ' — ' . $this->language() . '.wikipedia.org';
    }

    public function getURI(): string
    {
        return 'https://' . $this->language() . '.wikipedia.org/';
    }

    public function collectData(): void
    {
        $language = $this->language();
        $dom = getSimpleHTMLDOM($this->mainPageUrl());

        match ($this->subject()) {
            'dyk' => $this->collectDidYouKnow($dom, $language),
            'itd' => $this->collectOnThisDay($dom, $language),
            default => $this->collectFeatured($dom, $language),
        };

        if ($this->items === []) {
            throwServerException('No content found on the main page. The layout may have changed.');
        }
    }

    private function language(): string
    {
        $language = (string) ($this->getInput('language') ?? 'en');

        return isset(self::MAIN_PAGES[$language]) === true ? $language : 'en';
    }

    private function subject(): string
    {
        return match ($this->queriedContext) {
            self::CONTEXT_DYK => 'dyk',
            self::CONTEXT_ITD => 'itd',
            default => 'tfa',
        };
    }

    private function mainPageUrl(): string
    {
        return $this->getURI() . 'wiki/' . rawurlencode(self::MAIN_PAGES[$this->language()]);
    }

    private function loadFull(): bool
    {
        return (bool) $this->getInput('fullarticle');
    }

    private function timestamp(): int
    {
        $today = strtotime('today');

        return $today !== false ? $today : time();
    }

    private function collectFeatured(\Dom\HTMLDocument $dom, string $language): void
    {
        $block = $this->findBlock($dom, $language, 'tfa');
        if ($block === null) {
            return;
        }

        $link = $this->articleLink($block);
        if ($link === null) {
            return;
        }

        $uri = urljoin($this->getURI(), trim($link->getAttribute('href') ?? ''));
        $title = $this->linkTitle($link);

        $this->cleanElement($block);
        $content = break_annoying_html_tags($block->innerHTML);

        if ($this->loadFull() === true) {
            $full = $this->loadFullArticle($uri);
            if ($full !== '') {
                $content = $full;
            }
        }

        $this->items[] = [
            'title' => $title,
            'uri' => $uri,
            'content' => $content !== '' ? $content : e($title),
            'timestamp' => $this->timestamp(),
            'uid' => $uri,
        ];
    }

    private function collectDidYouKnow(\Dom\HTMLDocument $dom, string $language): void
    {
        $block = $this->findBlock($dom, $language, 'dyk');
        if ($block === null) {
            return;
        }

        $this->removeService($block);
        $timestamp = $this->timestamp();

        if ($this->loadFull() === false) {
            $this->removeMedia($block);
            $this->cleanElement($block);
            $content = break_annoying_html_tags($block->innerHTML);
            if ($content === '') {
                return;
            }

            $title = $this->blockTitle($dom, $block, $language, 'dyk');

            $this->items[] = [
                'title' => $title !== '' ? $title : 'Did you know?',
                'uri' => $this->mainPageUrl(),
                'content' => $content,
                'timestamp' => $timestamp,
                'uid' => $this->getURI() . '#dyk-' . gmdate('Y-m-d', $timestamp),
            ];

            return;
        }

        foreach ($block->querySelectorAll('ul') as $list) {
            foreach ($list->querySelectorAll('li') as $entry) {
                $link = $this->articleLink($entry);
                if ($link === null) {
                    continue;
                }

                $uri = urljoin($this->getURI(), trim($link->getAttribute('href') ?? ''));
                $title = $this->text($entry);
                if ($title === '') {
                    $title = $this->linkTitle($link);
                }

                $this->cleanElement($entry);
                $content = break_annoying_html_tags($entry->innerHTML);

                $full = $this->loadFullArticle($uri);
                if ($full !== '') {
                    $content = $full;
                }

                $this->items[] = [
                    'title' => $title,
                    'uri' => $uri,
                    'content' => $content !== '' ? $content : e($title),
                    'timestamp' => $timestamp,
                    'uid' => $uri,
                ];
            }
        }
    }

    private function collectOnThisDay(\Dom\HTMLDocument $dom, string $language): void
    {
        $block = $this->findBlock($dom, $language, 'itd');
        if ($block === null) {
            throwClientException('The "In this day" section is not available for this language.');
        }

        $title = $this->blockTitle($dom, $block, $language, 'itd');
        $link = $this->articleLink($block);
        $uri = $link !== null ? urljoin($this->getURI(), trim($link->getAttribute('href') ?? '')) : $this->getURI();
        $timestamp = $this->timestamp();

        $this->cleanElement($block);
        $content = break_annoying_html_tags($block->innerHTML);

        $this->items[] = [
            'title' => $title !== '' ? $title : 'In this day',
            'uri' => $uri,
            'content' => $content !== '' ? $content : e($title),
            'timestamp' => $timestamp,
            'uid' => $uri . '#' . gmdate('Y-m-d', $timestamp),
        ];
    }

    private function findBlock(\Dom\HTMLDocument $dom, string $language, string $subject): ?\Dom\Element
    {
        if ($language === 'fr') {
            return $this->frenchBlock($dom, self::FRENCH_HEADINGS[$subject]);
        }

        if ($language === 'nl' && $subject === 'itd') {
            $anchor = $dom->querySelector('[id="segment-In_de_geschiedenis"]');

            return $anchor?->parentElement?->nextElementSibling?->querySelector('td');
        }

        if ($language === 'eo' && $subject === 'itd') {
            return null;
        }

        $selector = match ($language) {
            'en' => match ($subject) {
                'dyk' => '#mp-dyk',
                'itd' => '#mp-otd',
                default => '#mp-tfa',
            },
            'ru' => match ($subject) {
                'dyk' => '#main-dyk .main-box-content',
                'itd' => '#main-itd .main-box-content',
                default => '#main-tfa .main-box-content',
            },
            'de' => match ($subject) {
                'dyk' => '#wissenswertes .hauptseite-box-content',
                'itd' => '#ereignisse .hauptseite-box-content',
                default => '#artikel .hauptseite-box-content',
            },
            'nl' => match ($subject) {
                'dyk' => '[id="segment-Wist_je_dat"] .hp-segment-content',
                default => '[id="segment-Uitgelicht"] .hp-segment-content',
            },
            'eo' => match ($subject) {
                'dyk' => '[id="segment-Ĉu_vi_scias_ke...?"] .hp-segment-content',
                default => '[id="segment-Artikolo_de_la_Monato"] .hp-segment-content',
            },
            default => '',
        };

        return $selector !== '' ? $dom->querySelector($selector) : null;
    }

    private function frenchBlock(\Dom\HTMLDocument $dom, string $needle): ?\Dom\Element
    {
        foreach ($dom->querySelectorAll('div.accueil_2017_cadre') as $cadre) {
            $heading = $cadre->querySelector('h2');
            if ($heading === null) {
                continue;
            }

            $text = mb_strtolower($this->text($heading), 'UTF-8');
            if ($text !== '' && str_starts_with($text, $needle) === true) {
                return $cadre;
            }
        }

        return null;
    }

    private function blockTitle(\Dom\HTMLDocument $dom, \Dom\Element $block, string $language, string $subject): string
    {
        if ($language === 'fr') {
            $heading = $block->querySelector('h2');

            return $heading !== null ? $this->text($heading) : '';
        }

        $selector = match ($language) {
            'en' => $subject === 'dyk' ? '#mp-dyk-h2' : '#mp-otd-h2',
            'ru' => $subject === 'dyk' ? '#main-dyk .main-header' : '#main-itd .main-header',
            'de' => $subject === 'dyk' ? '#wissenswertes .hauptseite-box-title' : '#ereignisse .hauptseite-box-title',
            'nl' => $subject === 'dyk' ? '[id="segment-Wist_je_dat"] .hp-segment-title' : '[id="segment-In_de_geschiedenis"] .hp-segment-title',
            'eo' => '[id="segment-Ĉu_vi_scias_ke...?"] .hp-segment-title',
            default => '',
        };

        $heading = $selector !== '' ? $dom->querySelector($selector) : null;

        return $heading !== null ? $this->text($heading) : '';
    }

    private function articleLink(\Dom\Element $scope): ?\Dom\Element
    {
        foreach ($scope->querySelectorAll('b a[href], strong a[href]') as $anchor) {
            if ($this->isArticleHref(trim($anchor->getAttribute('href') ?? '')) === true) {
                return $anchor;
            }
        }

        foreach ($scope->querySelectorAll('a[href]') as $anchor) {
            if ($anchor->querySelector('img') !== null) {
                continue;
            }

            if ($this->isArticleHref(trim($anchor->getAttribute('href') ?? '')) === true) {
                return $anchor;
            }
        }

        return null;
    }

    private function isArticleHref(string $href): bool
    {
        $position = strpos($href, '/wiki/');
        if ($position === false) {
            return false;
        }

        $target = rawurldecode(substr($href, $position + 6));

        return $target !== '' && str_contains($target, ':') === false && str_contains($target, '#') === false;
    }

    private function linkTitle(\Dom\Element $link): string
    {
        $title = trim($link->getAttribute('title') ?? '');

        return $title !== '' ? $title : $this->text($link);
    }

    private function text(\Dom\Element $element): string
    {
        $text = $element->textContent ?? '';
        $collapsed = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text);

        return trim(is_string($collapsed) === true ? $collapsed : $text);
    }

    private function cleanElement(\Dom\Element $element): void
    {
        $this->removeService($element);
        $this->prepare($element);
    }

    private function removeService(\Dom\Element $element): void
    {
        foreach ($element->querySelectorAll(implode(', ', self::DROP_SELECTORS)) as $node) {
            $node->remove();
        }
    }

    private function removeMedia(\Dom\Element $element): void
    {
        foreach ($element->querySelectorAll(implode(', ', self::MEDIA_SELECTORS)) as $node) {
            $node->remove();
        }
    }

    private function prepare(\Dom\Element $element): void
    {
        $this->resetStyles($element);
        $this->absolutize($element);
        $this->applyStyles($element);
        $this->stripAttributes($element);
        $this->collapseSpacers($element);
    }

    private function resetStyles(\Dom\Element $element): void
    {
        $element->removeAttribute('style');

        foreach ($element->querySelectorAll('*') as $node) {
            $node->removeAttribute('style');
        }
    }

    private function absolutize(\Dom\Element $element): void
    {
        $base = $this->getURI();

        foreach ($element->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($base, $href));
            }
        }

        foreach ($element->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '') {
                $src = trim($img->getAttribute('data-src') ?? '');
            }
            if ($src !== '') {
                $img->setAttribute('src', urljoin($base, $src));
            }

            foreach (self::SIZE_ATTRIBUTES as $attribute) {
                $img->removeAttribute($attribute);
            }

            $img->setAttribute('loading', 'lazy');
        }

        foreach ($element->querySelectorAll('table, tr, td, th') as $node) {
            foreach (self::SIZE_ATTRIBUTES as $attribute) {
                $node->removeAttribute($attribute);
            }
        }
    }

    private function applyStyles(\Dom\Element $element): void
    {
        $map = [
            'img' => self::CSS['img'],
            'figure' => self::CSS['figure'],
            'picture' => self::CSS['figure'],
            'ul' => self::CSS['ul'],
            'ol' => self::CSS['ol'],
            'li' => self::CSS['li'],
            'p' => self::CSS['p'],
            'blockquote' => self::CSS['quote'],
            'table' => self::CSS['table'],
            'td' => self::CSS['cell'],
            'th' => self::CSS['cell'],
            'h2' => self::CSS['heading'],
            'h3' => self::CSS['heading'],
            'h4' => self::CSS['heading'],
        ];

        foreach ($element->querySelectorAll('*') as $node) {
            $style = $map[$node->localName] ?? '';
            if ($style !== '') {
                $node->setAttribute('style', $style);
            }
        }

        foreach ($element->querySelectorAll('.thumb, .thumbinner, .floatright, .floatleft, .tright, .tleft') as $node) {
            $node->setAttribute('style', self::CSS['figure']);
        }

        foreach ($element->querySelectorAll('figcaption, .thumbcaption, .ts-Врезка-подпись') as $node) {
            $node->setAttribute('style', self::CSS['caption']);
        }

        foreach ($element->querySelectorAll('.quote, .ts-Врезка, .ts-Начало_цитаты-quote') as $node) {
            $node->setAttribute('style', self::CSS['quote']);
        }

        foreach ($element->querySelectorAll('.poem, .ts-Врезка-содержание') as $node) {
            $node->setAttribute('style', self::CSS['plain']);
        }

        foreach ($element->querySelectorAll('a') as $anchor) {
            if ($anchor->querySelector('img') !== null && $this->text($anchor) === '') {
                $anchor->setAttribute('style', self::CSS['imglink']);
            }
        }
    }

    private function stripAttributes(\Dom\Element $element): void
    {
        foreach ($element->querySelectorAll('*') as $node) {
            $remove = [];
            foreach ($node->attributes as $attribute) {
                if (in_array($attribute->name, self::KEEP_ATTRIBUTES, true) === false) {
                    $remove[] = $attribute->name;
                }
            }

            foreach ($remove as $name) {
                $node->removeAttribute($name);
            }
        }
    }

    private function collapseSpacers(\Dom\Element $element): void
    {
        foreach ($element->querySelectorAll('br') as $br) {
            $next = $br->nextSibling;
            while ($next instanceof \Dom\Text === true && trim($next->textContent ?? '') === '') {
                $next = $next->nextSibling;
            }

            if ($next instanceof \Dom\Element === true && $next->localName === 'br') {
                $br->remove();
            }
        }

        foreach ($element->querySelectorAll(implode(', ', self::SPACER_TAGS)) as $node) {
            if ($node->querySelector('img, picture, table, ul, ol, dl, figure, video, audio, iframe, hr') !== null) {
                continue;
            }

            if ($this->text($node) === '') {
                $node->remove();
            }
        }
    }

    private function loadFullArticle(string $uri): string
    {
        $cacheKey = 'article_' . md5($uri);
        $cached = $this->loadCacheValue($cacheKey);

        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        try {
            $dom = getSimpleHTMLDOM($uri);
        } catch (\HttpException $e) {
            $this->logger?->warning('Wikipedia article fetch failed: ' . $e->getMessage());

            return '';
        }

        $content = $dom->querySelector('#mw-content-text .mw-parser-output');
        if ($content === null) {
            $content = $dom->querySelector('.mw-body-content .mw-parser-output');
        }

        if ($content === null) {
            $this->logger?->warning('Wikipedia article body not found: ' . $uri);

            return '';
        }

        $this->removeService($content);
        $this->cutAtStopSections($content);
        $this->prepare($content);

        $html = break_annoying_html_tags($content->innerHTML);
        if ($html !== '') {
            $this->saveCacheValue($cacheKey, $html, self::ARTICLE_CACHE_TTL);
        }

        return $html;
    }

    private function cutAtStopSections(\Dom\Element $content): void
    {
        $children = [];
        foreach ($content->children as $child) {
            $children[] = $child;
        }

        $cut = false;
        foreach ($children as $child) {
            if ($cut === false) {
                $heading = in_array($child->localName, ['h2', 'h3'], true) === true ? $child : $child->querySelector('h2, h3');
                if ($heading !== null && $this->isStopHeading($this->text($heading)) === true) {
                    $cut = true;
                }
            }

            if ($cut === true) {
                $child->remove();
            }
        }
    }

    private function isStopHeading(string $heading): bool
    {
        if ($heading === '') {
            return false;
        }

        foreach (self::STOP_SECTIONS as $stop) {
            if (mb_strpos($heading, $stop) !== false) {
                return true;
            }
        }

        return false;
    }
}
