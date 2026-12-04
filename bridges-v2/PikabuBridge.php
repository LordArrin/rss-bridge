<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function sanitize_dom_element_attributes;
use function strip_invisible_unicode;
use function urljoin;
use function video_embed_provider;
use function video_embed_youtube_id;

final class PikabuBridge extends BridgeAbstract
{
    public const NAME = 'Pikabu';
    public const URI = 'https://pikabu.ru';
    public const DESCRIPTION = 'Displays posts by tag, community, user, or theme';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'По тегу' => [
            'tag' => [
                'name' => 'Тег',
                'exampleValue' => 'it',
                'required' => true,
            ],
            'filter' => [
                'name' => 'Sort order',
                'type' => 'list',
                'values' => [
                    'Fresh' => 'new',
                    'Best' => 'best',
                ],
                'defaultValue' => 'new',
            ],
        ],
        'По сообществу' => [
            'community' => [
                'name' => 'Сообщество',
                'exampleValue' => 'linux',
                'required' => true,
            ],
            'filter' => [
                'name' => 'Sort order',
                'type' => 'list',
                'values' => [
                    'All posts' => 'new',
                    'Hot' => 'hot',
                    'Best' => 'best',
                ],
                'defaultValue' => 'new',
            ],
        ],
        'By user' => [
            'user' => [
                'name' => 'User',
                'exampleValue' => 'balisangre',
                'required' => true,
            ],
            'user_filter' => [
                'name' => 'Sort order',
                'type' => 'list',
                'values' => [
                    'By time' => 'time',
                    'By rating' => 'rating',
                    '[Mine]' => 'mine',
                ],
                'defaultValue' => 'time',
            ],
        ],
        'By theme' => [
            'theme' => [
                'name' => 'Theme',
                'exampleValue' => 'animals',
                'required' => true,
            ],
            'theme_filter' => [
                'name' => 'Sort order',
                'type' => 'list',
                'values' => [
                    'Hot' => 'hot',
                    'Fresh' => 'new',
                    'Best' => 'best',
                ],
                'defaultValue' => 'hot',
            ],
        ],
    ];

    private const array SELECTORS_TO_REMOVE = [
        '.story__read-more',
        'a[hidden]',
    ];

    private const array TAGS_TO_DROP = [
        'script',
        'style',
        'iframe',
        'object',
        'embed',
        'svg',
        'math',
        'noscript',
        'template',
        'link',
        'meta',
        'base',
        'form',
        'input',
        'button',
        'canvas',
        'video',
        'audio',
        'source',
    ];

    private const array ALLOWED_TAGS = [
        'a',
        'b',
        'blockquote',
        'br',
        'figure',
        'h2',
        'h3',
        'i',
        'img',
        'li',
        'ol',
        'p',
        's',
        'ul',
    ];

    private const array ALLOWED_ATTRIBUTES = [
        'a' => ['href'],
        'img' => ['src', 'alt', 'style'],
    ];

    private const array CSS = [
        'image' => 'display: block; max-width: 500px; height: auto; margin: 10px 0;',
    ];

    public function getURI(): string
    {
        $tag = trim((string) $this->getInput('tag'));
        if ($tag !== '') {
            $uri = self::URI . '/tag/' . rawurlencode($tag);
            if ((string) $this->getInput('filter') === 'best') {
                $uri .= '/best';
            }
            return $uri;
        }

        $community = trim((string) $this->getInput('community'));
        if ($community !== '') {
            $uri = self::URI . '/community/' . rawurlencode($community);
            $filter = (string) $this->getInput('filter');
            if ($filter !== 'new' && $filter !== '') {
                $uri .= '/' . rawurlencode($filter);
            }
            return $uri;
        }

        $user = trim((string) $this->getInput('user'));
        if ($user !== '') {
            $uri = self::URI . '/@' . rawurlencode($user);
            $filter = (string) $this->getInput('user_filter');
            if ($filter !== 'time' && $filter !== '') {
                $uri .= '/' . rawurlencode($filter);
            }
            return $uri;
        }

        $theme = trim((string) $this->getInput('theme'));
        if ($theme !== '') {
            $uri = self::URI . '/themes/' . rawurlencode($theme);
            $filter = (string) $this->getInput('theme_filter');
            if ($filter !== 'hot' && $filter !== '') {
                $uri .= '?feed=' . rawurlencode($filter);
            }
            return $uri;
        }

        return parent::getURI();
    }

    public function getIcon(): string
    {
        return 'https://cs.pikabu.ru/assets/images/apple-touch-icon-152x152.png';
    }

    public function getName(): string
    {
        $tag = trim((string) $this->getInput('tag'));
        if ($tag !== '') {
            return parent::getName() . ' - Tag ' . $tag . ' (' . ($this->getKey('filter') ?? 'Fresh') . ')';
        }

        $community = trim((string) $this->getInput('community'));
        if ($community !== '') {
            return parent::getName() . ' - Community ' . $community . ' (' . ($this->getKey('filter') ?? 'All posts') . ')';
        }

        $user = trim((string) $this->getInput('user'));
        if ($user !== '') {
            return parent::getName() . ' - User ' . $user . ' (' . ($this->getKey('user_filter') ?? 'By time') . ')';
        }

        $theme = trim((string) $this->getInput('theme'));
        if ($theme !== '') {
            return parent::getName() . ' - Theme ' . $theme . ' (' . ($this->getKey('theme_filter') ?? 'Hot') . ')';
        }

        return parent::getName();
    }

    public function collectData(): void
    {
        $dom = getSimpleHTMLDOM($this->getURI());

        foreach ($dom->querySelectorAll('article.story') as $post) {
            $time = $post->querySelector('time.story__datetime') ?? $post->querySelector('time');
            $titleElement = $post->querySelector('.story__title-link') ?? $post->querySelector('.story__title a');
            $content = $post->querySelector('.story__content-inner') ?? $post->querySelector('.story__content');

            if ($time === null || $titleElement === null || $content === null) {
                continue;
            }

            $titleHref = $titleElement->getAttribute('href') ?? '';
            if ($titleHref === '' || str_contains($titleHref, 'from=cpm') === true) {
                continue;
            }

            $this->cleanContent($content, $titleHref);

            $item = [
                'title' => strip_invisible_unicode(trim($titleElement->textContent ?? '')),
                'uri' => urljoin(self::URI . '/', $titleHref),
                'content' => trim(break_annoying_html_tags($content->innerHTML)),
                'categories' => $this->extractCategories($post),
            ];

            $author = strip_invisible_unicode(trim($post->getAttribute('data-author-name') ?? ''));
            if ($author !== '') {
                $item['author'] = $author;
            }

            $timestamp = strtotime($time->getAttribute('datetime') ?? '');
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }
    }

    private function cleanContent(\Dom\Element $content, string $titleHref): void
    {
        $this->removeJunk($content);
        $this->replaceGifx($content);
        $this->replaceVideoPlayers($content);
        $this->unwrapRedirectLinks($content);
        $this->normalizeImages($content, $titleHref);
        $this->unwrapDisallowedTags($content);
        $this->finalizeAttributes($content);
        $this->collapseWhitespace($content);
    }

    private function removeJunk(\Dom\Element $content): void
    {
        $selectors = array_merge(self::SELECTORS_TO_REMOVE, self::TAGS_TO_DROP);

        foreach ($content->querySelectorAll(implode(', ', $selectors)) as $element) {
            $element->remove();
        }
    }

    private function replaceGifx(\Dom\Element $content): void
    {
        foreach ($content->querySelectorAll('[data-type="gifx"]') as $element) {
            $src = $element->getAttribute('data-source') ?? '';
            $document = $element->ownerDocument;
            if ($src === '' || $document === null) {
                $element->remove();
                continue;
            }

            $img = $document->createElement('img');
            $img->setAttribute('src', $src);
            $element->replaceWith($img);
        }
    }

    private function replaceVideoPlayers(\Dom\Element $content): void
    {
        foreach ($content->querySelectorAll('[data-type="video"]') as $element) {
            $src = $element->getAttribute('data-source') ?? '';
            if (video_embed_provider($src) === 'youtube') {
                $id = video_embed_youtube_id($src);
                if ($id !== null) {
                    $src = 'https://www.youtube.com/watch?v=' . $id;
                }
            }

            $this->replaceWithVideoLink($element, $src, $element->getAttribute('data-thumbnail-url') ?? '');
        }

        foreach ($content->querySelectorAll('[data-type="video-file"]') as $element) {
            $source = $element->querySelector('source');
            $src = $source !== null ? ($source->getAttribute('src') ?? '') : ($element->getAttribute('data-video-url') ?? '');
            $this->replaceWithVideoLink($element, $src, $element->getAttribute('data-poster') ?? '');
        }
    }

    private function replaceWithVideoLink(\Dom\Element $element, string $src, string $thumbnail): void
    {
        $document = $element->ownerDocument;
        if ($src === '' || $document === null) {
            $element->remove();
            return;
        }

        $link = $document->createElement('a');
        $link->setAttribute('href', $src);

        if ($thumbnail !== '') {
            $img = $document->createElement('img');
            $img->setAttribute('src', $thumbnail);
            $link->append($img);
        } else {
            $link->textContent = 'Video';
        }

        $paragraph = $document->createElement('p');
        $paragraph->append($link);
        $element->replaceWith($paragraph);
    }

    private function unwrapRedirectLinks(\Dom\Element $content): void
    {
        foreach ($content->querySelectorAll('a[href]') as $link) {
            $href = $link->getAttribute('href') ?? '';
            if ($href === '') {
                continue;
            }

            $absolute = urljoin(self::URI . '/', $href);
            if (str_starts_with($absolute, self::URI . '/') === false) {
                continue;
            }

            $queryString = parse_url($absolute, PHP_URL_QUERY);
            if (is_string($queryString) === false || $queryString === '') {
                continue;
            }

            $query = [];
            parse_str($queryString, $query);
            $target = $query['u'] ?? null;
            if (is_string($target) === true && preg_match('#^https?://#i', $target) === 1) {
                $link->setAttribute('href', $target);
            }
        }
    }

    private function normalizeImages(\Dom\Element $content, string $titleHref): void
    {
        $postUri = urljoin(self::URI . '/', $titleHref);

        foreach ($content->querySelectorAll('img') as $img) {
            $src = $img->getAttribute('data-large-image') ?? '';
            if ($src === '') {
                $src = $img->getAttribute('data-src') ?? '';
            }
            if ($src === '') {
                $src = $img->getAttribute('src') ?? '';
            }
            if ($src === '') {
                continue;
            }

            $alt = $img->getAttribute('alt') ?? '';
            $this->removeAllAttributes($img);
            $img->setAttribute('src', $src);
            if ($alt !== '') {
                $img->setAttribute('alt', $alt);
            }
            $img->setAttribute('style', self::CSS['image']);

            $parent = $img->parentElement;
            if ($parent === null || $parent->localName !== 'a') {
                continue;
            }

            $parentHref = $parent->getAttribute('href') ?? '';
            if ($parentHref !== '' && urljoin(self::URI . '/', $parentHref) === $postUri) {
                $parent->replaceWith($img);
            }
        }
    }

    private function unwrapDisallowedTags(\Dom\Element $content): void
    {
        foreach ($content->querySelectorAll('*') as $element) {
            if (in_array($element->localName, self::ALLOWED_TAGS, true) === true) {
                continue;
            }

            if ($element->parentElement === null) {
                continue;
            }

            $child = $element->firstChild;
            while ($child !== null) {
                $element->before($child);
                $child = $element->firstChild;
            }

            $element->remove();
        }
    }

    private function finalizeAttributes(\Dom\Element $content): void
    {
        foreach ($content->querySelectorAll('*') as $element) {
            $localName = $element->localName;
            if ($localName !== 'a' && $localName !== 'img') {
                $this->removeAllAttributes($element);
                continue;
            }

            $attribute = $localName === 'a' ? 'href' : 'src';
            $value = $element->getAttribute($attribute) ?? '';
            if ($value !== '') {
                $element->setAttribute($attribute, urljoin(self::URI . '/', $value));
            }

            sanitize_dom_element_attributes($element, self::ALLOWED_ATTRIBUTES);
        }
    }

    private function removeAllAttributes(\Dom\Element $element): void
    {
        $names = [];
        foreach ($element->attributes as $attribute) {
            $names[] = $attribute->name;
        }

        foreach ($names as $name) {
            $element->removeAttribute($name);
        }
    }

    private function collapseWhitespace(\Dom\Element $content): void
    {
        $elements = [$content];
        foreach ($content->querySelectorAll('*') as $element) {
            $elements[] = $element;
        }

        foreach ($elements as $element) {
            foreach (iterator_to_array($element->childNodes) as $child) {
                if ($child instanceof \Dom\Text === false) {
                    continue;
                }

                $text = $child->textContent ?? '';
                $collapsed = preg_replace('/\s+/u', ' ', $text);
                if (is_string($collapsed) === true && $collapsed !== $text) {
                    $child->textContent = $collapsed;
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function extractCategories(\Dom\Element $post): array
    {
        $categories = [];

        foreach ($post->querySelectorAll('.tags__tag') as $tag) {
            if (($tag->getAttribute('data-tag') ?? '') === '') {
                continue;
            }

            $text = strip_invisible_unicode(trim($tag->textContent ?? ''));
            if ($text !== '') {
                $categories[] = $text;
            }
        }

        foreach (['.story__community-name', 'a.story__topic'] as $selector) {
            $element = $post->querySelector($selector);
            if ($element === null) {
                continue;
            }

            $text = strip_invisible_unicode(trim($element->textContent ?? ''));
            if ($text !== '') {
                $categories[] = $text;
            }
        }

        return array_values(array_unique($categories));
    }
}
