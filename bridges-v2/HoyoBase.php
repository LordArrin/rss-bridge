<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function parseHtmlFragment;
use function urljoin;
use function video_embed_url;

use const VIDEO_EMBED_ALLOW;

abstract class HoyoBase extends BridgeAbstract
{
    public const string LANGUAGE_DEFAULT = 'en-us';
    public const int LIMIT_MIN = 1;
    public const int LIMIT_DEFAULT = 5;
    public const int LIMIT_MAX = 20;
    public const int CACHE_TIMEOUT = 18000;

    protected const array LANGUAGE_VALUES = [
        'Chinese' => 'zh-tw',
        'English' => 'en-us',
        'French' => 'fr-fr',
        'German' => 'de-de',
        'Indonesian' => 'id-id',
        'Japanese' => 'ja-jp',
        'Korean' => 'ko-kr',
        'Portuguese' => 'pt-pt',
        'Russian' => 'ru-ru',
        'Spanish' => 'es-es',
        'Thai' => 'th-th',
        'Vietnamese' => 'vi-vn',
    ];

    public const PARAMETERS = [
        '' => [
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::LIMIT_DEFAULT,
            ],
            'language' => [
                'name' => 'Language',
                'type' => 'list',
                'values' => self::LANGUAGE_VALUES,
                'defaultValue' => self::LANGUAGE_DEFAULT,
            ],
        ],
    ];

    protected const array CSS = [
        'img' => 'display:block; float:none; clear:both; max-width:800px; width:auto; height:auto; margin:16px 0; padding:0;',
        'imglink' => 'display:block; float:none; clear:both;',
        'block' => 'display:block; float:none; clear:both; text-align:left;',
        'p' => 'margin:8px 0; text-align:left;',
        'heading' => 'margin:16px 0 8px 0; text-align:left;',
        'table' => 'border-collapse:collapse; max-width:100%; margin:12px 0; font-size:95%;',
        'cell' => 'border:1px solid #ccc; padding:6px 8px; vertical-align:top; text-align:left;',
        'iframe' => 'display:block; float:none; clear:both; width:100%; max-width:1280px; aspect-ratio:16/9; height:auto; margin:16px 0; border:0;',
        'hr' => 'margin:16px 0;',
    ];

    private const array KEEP_ATTRIBUTES = [
        'href', 'src', 'alt', 'title', 'style', 'loading', 'colspan', 'rowspan',
        'width', 'height', 'allow', 'allowfullscreen', 'frameborder',
    ];

    private const array SIZE_ATTRIBUTES = ['width', 'height', 'align', 'valign', 'border', 'cellspacing', 'cellpadding'];

    abstract protected function getApiUrl(int $limit, string $language): string;

    abstract protected function getArticleUrl(int $infoId): string;

    abstract protected function getBannerKey(): string;

    public function collectData(): void
    {
        $limit = max(self::LIMIT_MIN, min(self::LIMIT_MAX, self::int($this->getInput('limit'), self::LIMIT_DEFAULT)));
        $language = $this->language();

        $response = getContents($this->getApiUrl($limit, $language));

        try {
            $json = Json::decode($response);
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON in API response: ' . $e->getMessage());
        }

        $data = self::arr($json);
        $retcode = self::int($data['retcode'] ?? null, 0);
        if ($retcode !== 0) {
            $message = self::str($data['message'] ?? null);
            throwServerException('API error ' . $retcode . ': ' . ($message !== '' ? $message : 'Unknown error'));
        }

        $list = self::arr(self::arr($data['data'] ?? null)['list'] ?? null);
        if ($list === []) {
            throwServerException('No news returned by the API. The layout may have changed.');
        }

        foreach ($list as $jsonItem) {
            $item = $this->buildItem(self::arr($jsonItem));
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwServerException('No articles could be extracted from the API response.');
        }
    }

    /**
     * @param array<array-key, mixed> $jsonExt
     */
    protected function getBannerUrl(array $jsonExt): string
    {
        $key = $this->getBannerKey();
        if ($key === '') {
            return '';
        }

        return self::firstUrl($jsonExt[$key] ?? null);
    }

    protected function processContentHtml(\Dom\Element $wrapper, string $sContent): void
    {
    }

    /**
     * @param array<array-key, mixed> $jsonItem
     * @return array<string, mixed>|null
     */
    private function buildItem(array $jsonItem): ?array
    {
        $infoId = self::int($jsonItem['iInfoId'] ?? null, 0);
        $title = trim(self::str($jsonItem['sTitle'] ?? null));
        if ($infoId <= 0 || $title === '') {
            return null;
        }

        $sContent = self::str($jsonItem['sContent'] ?? null);
        $articleHtml = $sContent !== '' ? $this->renderContent($sContent) : '';

        $bannerUrl = $this->bannerFromExt(self::str($jsonItem['sExt'] ?? null));
        $banner = '';
        if ($bannerUrl !== '') {
            $banner = '<p style="' . self::CSS['p'] . '"><img src="' . e($bannerUrl) . '" alt="" style="' . self::CSS['img'] . '" loading="lazy"></p>';
        }

        $content = $banner . $articleHtml;
        if ($content === '') {
            $intro = trim(self::str($jsonItem['sIntro'] ?? null));
            $content = $intro !== '' ? '<p style="' . self::CSS['p'] . '">' . e($intro) . '</p>' : '';
        }

        if ($content === '') {
            return null;
        }

        $item = [
            'title' => $title,
            'content' => break_annoying_html_tags($content, true),
            'uri' => urljoin(self::URI, $this->getArticleUrl($infoId)),
            'uid' => (string) $infoId,
        ];

        $timestamp = $this->startTime($jsonItem);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }

    private function renderContent(string $sContent): string
    {
        $body = parseHtmlFragment($sContent)?->querySelector('body');
        if ($body === null) {
            return '';
        }

        $this->processContentHtml($body, $sContent);
        $this->processYoutubeEmbeds($body);
        $this->normalize($body);

        return $body->innerHTML;
    }

    private function bannerFromExt(string $sExt): string
    {
        if ($sExt === '') {
            return '';
        }

        try {
            $jsonExt = Json::decode($sExt);
        } catch (\JsonException $e) {
            $this->logger?->warning('HoYoverse sExt is not valid JSON: ' . $e->getMessage());

            return '';
        }

        return is_array($jsonExt) === true ? $this->getBannerUrl($jsonExt) : '';
    }

    /**
     * @param array<array-key, mixed> $jsonItem
     */
    private function startTime(array $jsonItem): ?int
    {
        $value = trim(self::str($jsonItem['dtStartTime'] ?? null));
        if ($value === '') {
            $value = trim(self::str($jsonItem['dtCreateTime'] ?? null));
        }

        if ($value === '') {
            return null;
        }

        $parsed = strtotime($value);

        return $parsed !== false && $parsed > 0 ? $parsed : null;
    }

    private function language(): string
    {
        $language = self::str($this->getInput('language'));
        if ($language === '') {
            return self::LANGUAGE_DEFAULT;
        }

        return in_array($language, static::LANGUAGE_VALUES, true) === true ? $language : self::LANGUAGE_DEFAULT;
    }

    protected function normalize(\Dom\Element $node): void
    {
        $this->unwrapEmptyLinks($node);
        $this->limitImageSize($node);
        $this->alignTextLeft($node);
        $this->styleTables($node);
        $this->collapseSpacers($node);
        $this->stripAttributes($node);
    }

    protected function limitImageSize(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '') {
                $img->setAttribute('src', urljoin(self::URI, $src));
            }

            foreach (self::SIZE_ATTRIBUTES as $attribute) {
                $img->removeAttribute($attribute);
            }

            $img->setAttribute('style', self::CSS['img']);
            $img->setAttribute('loading', 'lazy');
        }
    }

    protected function alignTextLeft(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('p, div, span, h1, h2, h3, h4, h5, h6') as $element) {
            $element->removeAttribute('style');
            $element->removeAttribute('align');

            $css = match ($element->localName) {
                'p' => self::CSS['p'],
                'span' => '',
                'div' => self::CSS['block'],
                default => self::CSS['heading'],
            };

            if ($css !== '') {
                $element->setAttribute('style', $css);
            }
        }

        foreach ($node->querySelectorAll('a') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin(self::URI, $href));
            }

            $anchor->setAttribute('rel', 'noopener');

            if ($anchor->querySelector('img') !== null && trim($anchor->textContent ?? '') === '') {
                $anchor->setAttribute('style', self::CSS['imglink']);
            }
        }

        foreach ($node->querySelectorAll('hr') as $rule) {
            $rule->setAttribute('style', self::CSS['hr']);
        }
    }

    protected function styleTables(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('colgroup') as $group) {
            $group->remove();
        }

        foreach ($node->querySelectorAll('table') as $table) {
            foreach (self::SIZE_ATTRIBUTES as $attribute) {
                $table->removeAttribute($attribute);
            }

            $table->setAttribute('style', self::CSS['table']);
        }

        foreach ($node->querySelectorAll('td, th') as $cell) {
            foreach (self::SIZE_ATTRIBUTES as $attribute) {
                $cell->removeAttribute($attribute);
            }

            $cell->setAttribute('style', self::CSS['cell']);
        }
    }

    protected function unwrapEmptyLinks(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('a') as $anchor) {
            if (trim($anchor->getAttribute('href') ?? '') === '') {
                $children = [];
                foreach ($anchor->childNodes as $child) {
                    $children[] = $child;
                }

                $anchor->replaceWith(...$children);
            }
        }
    }

    protected function collapseSpacers(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('br') as $br) {
            $next = $br->nextSibling;
            while ($next instanceof \Dom\Text === true && trim($next->textContent ?? '') === '') {
                $next = $next->nextSibling;
            }

            if ($next instanceof \Dom\Element === true && $next->localName === 'br') {
                $br->remove();
            }
        }

        foreach ($node->querySelectorAll('p, div, span') as $element) {
            if ($element->querySelector('img, iframe, video, table, ul, ol, hr, br') !== null) {
                continue;
            }

            if (self::text($element) === '') {
                $element->remove();
            }
        }
    }

    protected function stripAttributes(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('*') as $element) {
            $remove = [];
            foreach ($element->attributes as $attribute) {
                if (in_array($attribute->name, self::KEEP_ATTRIBUTES, true) === false) {
                    $remove[] = $attribute->name;
                }
            }

            foreach ($remove as $name) {
                $element->removeAttribute($name);
            }
        }
    }

    protected function processYoutubeEmbeds(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('iframe') as $iframe) {
            $this->replaceYoutubeEmbed($iframe);
        }

        foreach ($node->querySelectorAll('div.ttr-video-frame') as $frame) {
            if ($frame->querySelector('iframe, video, img') === null) {
                $frame->remove();
            }
        }
    }

    protected function replaceYoutubeEmbed(\Dom\Element $embed): void
    {
        $src = trim($embed->getAttribute('src') ?? '');
        if ($src === '') {
            return;
        }

        $playerUrl = video_embed_url($src);
        if ($playerUrl === null) {
            return;
        }

        $document = $embed->ownerDocument;
        if ($document === null) {
            return;
        }

        $iframe = $document->createElement('iframe');
        $iframe->setAttribute('src', $playerUrl);
        $iframe->setAttribute('width', '1280');
        $iframe->setAttribute('height', '720');
        $iframe->setAttribute('title', 'HoYoverse video');
        $iframe->setAttribute('loading', 'lazy');
        $iframe->setAttribute('frameborder', '0');
        $iframe->setAttribute('allow', VIDEO_EMBED_ALLOW);
        $iframe->setAttribute('allowfullscreen', '');
        $iframe->setAttribute('style', self::CSS['iframe']);

        $embed->replaceWith($iframe);
    }

    protected static function firstUrl(mixed $value): string
    {
        if (is_array($value) === false) {
            return '';
        }

        foreach ($value as $entry) {
            if (is_array($entry) === false) {
                continue;
            }

            $url = trim(self::str($entry['url'] ?? null));
            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }

    protected static function text(\Dom\Element $element): string
    {
        $text = $element->textContent ?? '';
        $collapsed = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text);

        return trim(is_string($collapsed) === true ? $collapsed : $text);
    }

    protected static function str(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }

    protected static function int(mixed $value, int $default): int
    {
        if (is_int($value) === true) {
            return $value;
        }

        return is_string($value) === true && is_numeric($value) === true ? (int) $value : $default;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function arr(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }
}
