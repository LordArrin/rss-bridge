<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;
use function video_embed_iframe;

final class SteamAppNewsBridge extends BridgeAbstract
{
    public const NAME = 'Steam App News';
    public const URI = 'https://steamcommunity.com/';
    public const DESCRIPTION = 'Get the latest news for a game on Steam';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const string API_TARGET = 'https://api.steampowered.com/ISteamNews/GetNewsForApp/v2/';
    private const string CLAN_IMAGE_BASE = 'https://steamcdn-a.akamaihd.net/steamcommunity/public/images/clans';
    private const string CSS_WRAPPER = 'font-size:14px; line-height:1.6; word-wrap:break-word;';
    private const string CSS_IMG = 'display:block; max-width:100%; width:auto; height:auto; margin:8px 0;';
    private const string CSS_CODE = 'white-space:pre-wrap; overflow-wrap:break-word; word-break:break-word; margin:8px 0; padding:8px; font-family:monospace; font-size:13px;';
    private const string CSS_LIST = 'padding-left:24px; margin:8px 0; list-style-position:outside;';
    private const string CSS_LI = 'display:list-item; list-style-type:inherit; margin:4px 0;';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private const array DROP_TAGS = ['script', 'style', 'object', 'embed', 'applet', 'svg', 'math', 'link', 'meta', 'base', 'form', 'input', 'button', 'textarea', 'select'];

    public const PARAMETERS = [
        '' => [
            'appid' => [
                'name' => 'App ID',
                'title' => 'App ID (only digits). Find your App ID with steamdb.info',
                'type' => 'number',
                'exampleValue' => '1575940',
                'required' => true,
            ],
            'maxlength' => [
                'name' => 'Max Length',
                'title' => 'Maximum length for the content to return, 0 for full content',
                'type' => 'number',
                'defaultValue' => 0,
            ],
            'count' => [
                'name' => 'Count',
                'title' => '# of posts to retrieve',
                'type' => 'number',
                'defaultValue' => 10,
            ],
            'tags' => [
                'name' => 'Tag Filter',
                'title' => 'Comma-separated list of tags to filter by',
                'type' => 'text',
                'exampleValue' => 'patchnotes',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
            'embed_images' => [
                'name' => 'Embed images',
                'type' => 'list',
                'values' => [
                    'Auto (follow proxy)' => 'auto',
                    'Always embed' => 'on',
                    'Never embed' => 'off',
                ],
                'defaultValue' => 'auto',
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to Steam media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function collectData(): void
    {
        $appid = (int) $this->getInput('appid');
        $maxlength = (int) ($this->getInput('maxlength') ?? 0);
        $count = (int) ($this->getInput('count') ?? 20);
        $tags = (string) ($this->getInput('tags') ?? '');

        $url = self::API_TARGET . '?' . http_build_query([
            'appid' => $appid,
            'maxlength' => $maxlength,
            'count' => $count,
            'tags' => $tags,
        ]);

        $data = Json::decode($this->fetchContents($url));
        $appnews = is_array($data) === true ? ($data['appnews'] ?? null) : null;

        if (is_array($appnews) === false || isset($appnews['newsitems']) === false || is_array($appnews['newsitems']) === false) {
            throwServerException('News items not found in API response');
        }

        foreach ($appnews['newsitems'] as $newsItem) {
            if (is_array($newsItem) === true) {
                $this->items[] = $this->collectArticle($newsItem);
            }
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    private function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== self::DEFAULT_PROXY_PROFILE,
        };
    }

    private function embedImage(string $url): string
    {
        $profile = $this->getProfile();

        return media_embed_url_to_data_uri(
            $url,
            $this->cache,
            self::EMBED_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    /**
     * @param list<string> $headers
     */
    private function fetchContents(string $url, array $headers = [], int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url, $headers);
        }

        return getProtectedContents($url, $profile, [
            'headers' => $headers,
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    /**
     * @param array<string, mixed> $jsonItem
     * @return array<string, mixed>
     */
    private function collectArticle(array $jsonItem): array
    {
        $url = (string) ($jsonItem['url'] ?? '');
        $uri = str_replace(' ', '%20', $url);
        $gid = (string) ($jsonItem['gid'] ?? '');
        $author = (string) ($jsonItem['author'] ?? '');
        $contents = (string) ($jsonItem['contents'] ?? '');
        $feedName = (string) ($jsonItem['feedname'] ?? '');
        $feedType = $jsonItem['feed_type'] ?? null;

        $item = [
            'title' => (string) ($jsonItem['title'] ?? ''),
            'uri' => $uri,
            'uid' => $gid !== '' ? $gid : $uri,
        ];

        if ($author !== '') {
            $item['author'] = $author;
        }

        $date = $jsonItem['date'] ?? null;
        if (is_numeric($date) === true) {
            $item['timestamp'] = (int) $date;
        }

        $isBBCode = $feedName === 'steam_community_announcements' || (is_numeric($feedType) === true && (int) $feedType === 1);
        $html = $isBBCode === true ? $this->parseBBCode($contents) : $contents;
        $item['content'] = '<div style="' . self::CSS_WRAPPER . '">' . $this->cleanContent($html) . '</div>';

        return $item;
    }

    private function parseBBCode(string $text): string
    {
        $text = str_replace('{STEAM_CLAN_IMAGE}', self::CLAN_IMAGE_BASE, $text);
        $tokens = $this->tokenize($text);
        $index = 0;

        return $this->renderNodes($tokens, $index, [], false, false);
    }

    /**
     * Split raw BBCode into text / open / close / item tokens. Escaped brackets
     * (\[ \]) become literal text and are never treated as tag delimiters.
     *
     * @return list<array{0: string, 1?: string, 2?: string}>
     */
    private function tokenize(string $text): array
    {
        $parts = preg_split('/(\\\\[\[\]]|\[\/?(?:[a-zA-Z][a-zA-Z0-9]*|\*)[^\[\]]*\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return [['text', $text]];
        }

        $tokens = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if ($part === '\\[' || $part === '\\]') {
                $tokens[] = ['text', substr($part, 1)];
                continue;
            }

            $m = [];
            if (preg_match('/^\[(\/?)([a-zA-Z][a-zA-Z0-9]*|\*)([^\[\]]*)\]$/', $part, $m) === 1) {
                $closing = $m[1] === '/';
                $name = strtolower($m[2]);
                if ($name === '*') {
                    $tokens[] = $closing === true ? ['item_close'] : ['item'];
                } elseif ($closing === true) {
                    $tokens[] = ['close', $name];
                } else {
                    $tokens[] = ['open', $name, $m[3]];
                }
                continue;
            }

            $tokens[] = ['text', $part];
        }

        return $tokens;
    }

    /**
     * Recursively render tokens until a matching close tag (left unconsumed for
     * the caller) or, inside a list item, an item boundary.
     *
     * @param list<array{0: string, 1?: string, 2?: string}> $tokens
     * @param list<string> $stop
     */
    private function renderNodes(array $tokens, int &$index, array $stop, bool $itemStop, bool $pre): string
    {
        $html = '';
        $count = count($tokens);

        while ($index < $count) {
            $token = $tokens[$index];
            $kind = $token[0];

            if ($kind === 'close') {
                if (in_array($token[1] ?? '', $stop, true) === true) {
                    return $html;
                }
                $index++;
                continue;
            }

            if ($kind === 'item' || $kind === 'item_close') {
                if ($itemStop === true) {
                    return $html;
                }
                $index++;
                continue;
            }

            if ($kind === 'text') {
                $text = e($token[1] ?? '');
                $html .= $pre === true ? $text : nl2br($text);
                $index++;
                continue;
            }

            if ($kind === 'open') {
                $name = $token[1] ?? '';
                $attrs = $token[2] ?? '';
                $index++;

                if ($name === 'hr') {
                    $html .= '<hr>';
                    continue;
                }

                if ($name === 'list' || $name === 'olist') {
                    $html .= $this->renderList($tokens, $index, $name);
                    continue;
                }

                $innerPre = $pre === true || $name === 'code' || $name === 'c' || $name === 'noparse';
                $inner = $this->renderNodes($tokens, $index, [$name], false, $innerPre);
                if ($index < $count && $tokens[$index][0] === 'close' && ($tokens[$index][1] ?? '') === $name) {
                    $index++;
                }
                $html .= $this->renderTag($name, $attrs, $inner);
                continue;
            }

            $index++;
        }

        return $html;
    }

    /**
     * @param list<array{0: string, 1?: string, 2?: string}> $tokens
     */
    private function renderList(array $tokens, int &$index, string $tag): string
    {
        $items = [];
        $count = count($tokens);

        while ($index < $count) {
            $token = $tokens[$index];
            $kind = $token[0];

            if ($kind === 'close' && (($token[1] ?? '') === 'list' || ($token[1] ?? '') === 'olist')) {
                $index++;
                break;
            }

            if ($kind === 'item') {
                $index++;
                $items[] = $this->renderNodes($tokens, $index, ['list', 'olist'], true, false);
                continue;
            }

            $index++;
        }

        $html = $tag === 'olist' ? '<ol>' : '<ul>';
        foreach ($items as $item) {
            if (trim($item) !== '') {
                $html .= '<li>' . $item . '</li>';
            }
        }
        $html .= $tag === 'olist' ? '</ol>' : '</ul>';

        return $html;
    }

    private function renderTag(string $name, string $attrs, string $inner): string
    {
        $a = $this->parseAttrs($attrs);

        return match ($name) {
            'h1', 'h2', 'h3' => '<' . $name . '>' . $inner . '</' . $name . '>',
            'b' => '<strong>' . $inner . '</strong>',
            'i' => '<em>' . $inner . '</em>',
            'u' => '<u>' . $inner . '</u>',
            'strike' => '<s>' . $inner . '</s>',
            'p' => $this->renderParagraph($a['align'] ?? '', $inner),
            'spoiler' => '<details><summary>Spoiler</summary>' . $inner . '</details>',
            'expand' => '<details><summary>Details</summary>' . $inner . '</details>',
            'quote' => '<blockquote>' . $inner . '</blockquote>',
            'code' => '<pre><code>' . $inner . '</code></pre>',
            'c' => '<code>' . $inner . '</code>',
            'noparse' => '<span>' . $inner . '</span>',
            'img' => $this->renderImage($a['src'] ?? '', $inner),
            'url' => $this->renderUrl($a[''] ?? '', $inner),
            'dynamiclink' => $this->renderDynamicLink($a['href'] ?? '', $inner),
            'previewyoutube' => $this->renderYoutube($a[''] ?? ''),
            'video' => $this->renderVideo($a),
            'table', 'tr', 'th', 'td' => '<' . $name . '>' . $inner . '</' . $name . '>',
            default => $inner,
        };
    }

    /**
     * @return array<string, string>
     */
    private function parseAttrs(string $attrs): array
    {
        $result = [];

        $m = [];
        if (preg_match('/^\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', $attrs, $m) === 1) {
            $result[''] = $this->attrValue($m, 1);
        }

        $matches = [];
        if (preg_match_all('/([a-zA-Z][a-zA-Z0-9]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', $attrs, $matches, PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                $result[strtolower($match[1])] = $this->attrValue($match, 2);
            }
        }

        return $result;
    }

    /**
     * @param array<array-key, string> $m
     */
    private function attrValue(array $m, int $base): string
    {
        $double = $m[$base] ?? '';
        $single = $m[$base + 1] ?? '';
        $bare = $m[$base + 2] ?? '';

        if ($double !== '') {
            return $double;
        }
        if ($single !== '') {
            return $single;
        }

        return $bare;
    }

    private function renderParagraph(string $align, string $inner): string
    {
        $style = $align !== '' ? ' style="text-align:' . e($align) . ';"' : '';

        return '<p' . $style . '>' . $inner . '</p>';
    }

    private function renderImage(string $src, string $inner): string
    {
        $url = $src !== '' ? e($src) : $inner;

        return '<img src="' . $url . '" alt="">';
    }

    private function renderUrl(string $href, string $inner): string
    {
        if ($href !== '') {
            return '<a href="' . e($href) . '">' . $inner . '</a>';
        }

        return '<a href="' . $inner . '">' . $inner . '</a>';
    }

    private function renderDynamicLink(string $href, string $inner): string
    {
        $text = trim($inner) !== '' ? $inner : e($href);

        return '<a href="' . e($href) . '">' . $text . '</a>';
    }

    private function renderYoutube(string $value): string
    {
        $videoId = explode(';', $value)[0];
        if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $videoId) !== 1) {
            return '';
        }

        return video_embed_iframe('https://www.youtube.com/watch?v=' . $videoId);
    }

    /**
     * @param array<string, string> $a
     */
    private function renderVideo(array $a): string
    {
        $mp4 = $a['mp4'] ?? '';
        $webm = $a['webm'] ?? '';
        $poster = $a['poster'] ?? '';

        $sources = '';
        if ($mp4 !== '') {
            $sources .= '<source src="' . e($mp4) . '" type="video/mp4">';
        }
        if ($webm !== '') {
            $sources .= '<source src="' . e($webm) . '" type="video/webm">';
        }
        if ($sources === '') {
            return '';
        }

        $posterAttr = $poster !== '' ? ' poster="' . e($poster) . '"' : '';

        return '<video controls preload="metadata" style="max-width:100%;"' . $posterAttr . '>' . $sources . '</video>';
    }

    private function cleanContent(string $html): string
    {
        $body = $this->fragmentBody($html);
        if ($body === null) {
            return break_annoying_html_tags($html, true);
        }

        $this->dropJunk($body);
        $this->styleCodeAndLists($body);
        $this->styleImages($body);
        $this->styleLinks($body);

        return break_annoying_html_tags($body->innerHTML, true);
    }

    private function fragmentBody(string $html): ?\Dom\Element
    {
        $fragment = parseHtmlFragment($html);

        return $fragment?->querySelector('body');
    }

    private function dropJunk(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll(implode(', ', self::DROP_TAGS)) as $node) {
            $node->remove();
        }
    }

    private function styleCodeAndLists(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('pre') as $pre) {
            $pre->setAttribute('style', self::CSS_CODE);
        }

        foreach ($body->querySelectorAll('ul, ol') as $list) {
            $list->setAttribute('style', 'list-style-type:' . $this->listMarker($list, $body) . '; ' . self::CSS_LIST);
        }

        foreach ($body->querySelectorAll('li') as $li) {
            $li->setAttribute('style', self::CSS_LI);
        }

        foreach ($body->querySelectorAll('li > p') as $p) {
            $p->setAttribute('style', 'margin:0;');
        }
    }

    private function listMarker(\Dom\Element $list, \Dom\Element $root): string
    {
        if ($list->localName === 'ol') {
            return 'decimal';
        }

        $depth = 0;
        $parent = $list->parentElement;
        while ($parent !== null && $parent->isSameNode($root) === false) {
            if ($parent->localName === 'ul' || $parent->localName === 'ol') {
                $depth++;
            }

            $parent = $parent->parentElement;
        }

        return match ($depth) {
            0 => 'disc',
            1 => 'circle',
            default => 'square',
        };
    }

    private function styleImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '') {
                $src = urljoin(self::URI, $src);
                if ($this->shouldEmbedImages() === true && str_starts_with($src, 'data:') === false) {
                    $src = $this->embedImage($src);
                }
                $img->setAttribute('src', $src);
            }

            $img->setAttribute('style', self::CSS_IMG);
            $img->setAttribute('loading', 'lazy');

            foreach (['align', 'hspace', 'vspace', 'width', 'height', 'border'] as $attribute) {
                $img->removeAttribute($attribute);
            }
        }
    }

    private function styleLinks(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href !== '') {
                $link->setAttribute('href', urljoin(self::URI, $href));
            }

            $link->setAttribute('rel', 'noopener');
        }
    }
}
