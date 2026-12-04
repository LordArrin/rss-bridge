<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function strip_invisible_unicode;
use function urljoin;

final class JustWatchBridge extends BridgeAbstract
{
    public const NAME = 'JustWatch';
    public const URI = 'https://www.justwatch.com';
    public const DESCRIPTION = 'Returns latest releases on streaming platforms';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int NAVBAR_LINK_INDEX = 1;
    private const string NAVBAR_LINK_SELECTOR = '.navbar__button__link';
    private const string CONTENT_TYPE_SELECTOR = '.filter-bar-content-type__item';
    private const string TIMELINE_SELECTOR = 'div.title-timeline';
    private const string PROVIDER_SELECTOR = 'div.provider-timeline';
    private const string TITLE_SELECTOR = 'div.horizontal-title-list__item';
    private const string POSTER_SELECTOR = '.title-poster__image > img';
    private const string BADGE_SELECTOR = '.title-poster__badge';
    private const string PROVIDER_LOGO_SELECTOR = 'picture > img';
    private const string POSTER_STYLE = 'max-width:100%; height:auto; display:block; margin:8px 0';

    public const PARAMETERS = [
        '' => [
            'country' => [
                'name' => 'Country',
                'defaultValue' => 'us',
                'type' => 'list',
                'values' => [
                    'North America' => [
                        'Bermuda' => 'bm',
                        'Canada' => 'ca',
                        'Mexico' => 'mx',
                        'United States' => 'us',
                    ],
                    'South America' => [
                        'Argentina' => 'ar',
                        'Bolivia' => 'bo',
                        'Brazil' => 'br',
                        'Chile' => 'cl',
                        'Colombia' => 'co',
                        'Ecuador' => 'ec',
                        'French Guiana' => 'gf',
                        'Paraguay' => 'py',
                        'Peru' => 'pe',
                        'Uruguay' => 'uy',
                        'Venezuela' => 've',
                    ],
                    'Europe' => [
                        'Albania' => 'al',
                        'Andorra' => 'ad',
                        'Austria' => 'at',
                        'Belgium' => 'be',
                        'Bosnia Herzegovina' => 'ba',
                        'Bulgaria' => 'bg',
                        'Croatia' => 'hr',
                        'Czech Republic' => 'cz',
                        'Denmark' => 'dk',
                        'Estonia' => 'ee',
                        'Finland' => 'fi',
                        'France' => 'fr',
                        'Germany' => 'de',
                        'Gibraltar' => 'gi',
                        'Greece' => 'gr',
                        'Guernsey' => 'gg',
                        'Hungary' => 'hu',
                        'Iceland' => 'is',
                        'Ireland' => 'ie',
                        'Italy' => 'it',
                        'Kosovo' => 'xk',
                        'Liechtenstein' => 'li',
                        'Lithuania' => 'lt',
                        'Macedonia' => 'mk',
                        'Malta' => 'mt',
                        'Moldova' => 'md',
                        'Monaco' => 'mc',
                        'Netherlands' => 'nl',
                        'Norway' => 'no',
                        'Poland' => 'pl',
                        'Portugal' => 'pt',
                        'Romania' => 'ro',
                        'Russia' => 'ru',
                        'San Marino' => 'sm',
                        'Serbia' => 'rs',
                        'Slovakia' => 'sk',
                        'Slovenia' => 'si',
                        'Spain' => 'es',
                        'Sweden' => 'se',
                        'Switzerland' => 'ch',
                        'Turkey' => 'tr',
                        'United Kingdom' => 'uk',
                        'Vatican City' => 'va',
                    ],
                    'Asia' => [
                        'Hong Kong' => 'hk',
                        'India' => 'in',
                        'Indonesia' => 'id',
                        'Japan' => 'jp',
                        'Lebanon' => 'lb',
                        'Malaysia' => 'my',
                        'Pakistan' => 'pk',
                        'Philippines' => 'ph',
                        'Singapore' => 'sg',
                        'South Korea' => 'kr',
                        'Taiwan' => 'tw',
                        'Thailand' => 'th',
                    ],
                    'Central America' => [
                        'Costa Rica' => 'cr',
                        'El Salvador' => 'sv',
                        'Guatemala' => 'gt',
                        'Honduras' => 'hn',
                        'Panama' => 'pa',
                    ],
                    'Africa' => [
                        'Algeria' => 'dz',
                        'Cape Verde' => 'cv',
                        'Equatorial Guinea' => 'gq',
                        'Ghana' => 'gh',
                        'Ivory Coast' => 'ci',
                        'Kenya' => 'ke',
                        'Libya' => 'ly',
                        'Mauritius' => 'mu',
                        'Morocco' => 'ma',
                        'Mozambique' => 'mz',
                        'Niger' => 'ne',
                        'Nigeria' => 'ng',
                        'Senegal' => 'sn',
                        'Seychelles' => 'sc',
                        'South Africa' => 'za',
                        'Tunisia' => 'tn',
                        'Uganda' => 'ug',
                        'Zambia' => 'zm',
                    ],
                    'Pacific' => [
                        'Australia' => 'au',
                        'Fiji' => 'fj',
                        'French Polynesia' => 'pf',
                        'New Zealand' => 'nz',
                    ],
                    'Middle East' => [
                        'Bahrain' => 'bh',
                        'Egypt' => 'eg',
                        'Iraq' => 'iq',
                        'Israel' => 'il',
                        'Jordan' => 'jo',
                        'Kuwait' => 'kw',
                        'Oman' => 'om',
                        'Palestine' => 'ps',
                        'Qatar' => 'qa',
                        'Saudi Arabia' => 'sa',
                        'United Arab Emirates' => 'ae',
                        'Yemen' => 'ye',
                    ],
                ],
            ],
            'mediatype' => [
                'name' => 'Type',
                'defaultValue' => '0',
                'type' => 'list',
                'values' => [
                    'All' => 0,
                    'Movies' => 1,
                    'Series' => 2,
                ],
            ],
        ],
    ];

    public function getIcon(): string
    {
        return self::URI . '/appassets/favicon.ico';
    }

    public function getURI(): string
    {
        $country = trim((string) $this->getInput('country'));

        return $country !== '' ? self::URI . '/' . rawurlencode($country) : parent::getURI();
    }

    public function getName(): string
    {
        $country = $this->getKey('country');
        if ($country === null) {
            return parent::getName();
        }

        $type = $this->getKey('mediatype');

        return self::NAME . ' - ' . $country . ($type !== null ? ' - ' . $type : '');
    }

    public function collectData(): void
    {
        $country = trim((string) $this->getInput('country'));
        if ($country === '') {
            throwClientException('Select a country.');
        }

        $mediaType = (int) ($this->getInput('mediatype') ?? 0);

        $home = getSimpleHTMLDOM(self::URI . '/' . rawurlencode($country));
        $newUrl = $this->navbarUrl($home);
        if ($newUrl === '') {
            throwServerException('Could not find the New link in the site navigation. The page layout may have changed.');
        }

        $overview = getSimpleHTMLDOM($newUrl);
        $timelineUrl = $this->contentTypeUrl($overview, $mediaType);
        if ($timelineUrl === '') {
            throwServerException('Could not find the selected content type filter. The page layout may have changed.');
        }

        $page = getSimpleHTMLDOM($timelineUrl);
        $timeline = $page->querySelector(self::TIMELINE_SELECTOR);
        if ($timeline === null) {
            throwServerException('Could not find the release timeline. The page layout may have changed.');
        }

        foreach ($timeline->querySelectorAll(self::PROVIDER_SELECTOR) as $provider) {
            $providerName = $this->providerName($provider);

            foreach ($provider->querySelectorAll(self::TITLE_SELECTOR) as $title) {
                $item = $this->buildItem($title, $providerName);
                if ($item !== null) {
                    $this->items[] = $item;
                }
            }
        }

        if ($this->items === []) {
            throwServerException('No releases found for the selected country and type.');
        }
    }

    private function navbarUrl(\Dom\HTMLDocument $dom): string
    {
        $node = $dom->querySelectorAll(self::NAVBAR_LINK_SELECTOR)->item(self::NAVBAR_LINK_INDEX);
        if ($node instanceof \Dom\Element === false) {
            return '';
        }

        $href = trim($node->getAttribute('href') ?? '');

        return $href !== '' ? urljoin(self::URI . '/', $href) : '';
    }

    private function contentTypeUrl(\Dom\HTMLDocument $dom, int $index): string
    {
        $node = $dom->querySelectorAll(self::CONTENT_TYPE_SELECTOR)->item($index);
        if ($node instanceof \Dom\Element === false) {
            return '';
        }

        $href = trim($node->querySelector('a')?->getAttribute('href') ?? '');

        return $href !== '' ? urljoin(self::URI . '/', $href) : '';
    }

    private function providerName(\Dom\Element $provider): string
    {
        $logo = $provider->querySelector(self::PROVIDER_LOGO_SELECTOR);
        $alt = $logo !== null ? trim($logo->getAttribute('alt') ?? '') : '';

        return strip_invisible_unicode($alt);
    }

    private function posterUrl(\Dom\Element $poster): string
    {
        $src = trim($poster->getAttribute('src') ?? '');
        if ($src === '' || str_starts_with($src, 'data:') === true) {
            $src = trim($poster->getAttribute('data-src') ?? '');
        }

        if ($src === '' || str_starts_with($src, 'data:') === true) {
            return '';
        }

        return urljoin(self::URI . '/', $src);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildItem(\Dom\Element $title, string $providerName): ?array
    {
        $href = trim($title->querySelector('a[href]')?->getAttribute('href') ?? '');
        if ($href === '') {
            return null;
        }

        $uri = urljoin(self::URI . '/', $href);

        $poster = $title->querySelector(self::POSTER_SELECTOR);
        $media = $poster !== null ? strip_invisible_unicode(trim($poster->getAttribute('alt') ?? '')) : '';
        if ($media === '' && $providerName === '') {
            return null;
        }

        $badge = trim($title->querySelector(self::BADGE_SELECTOR)->textContent ?? '');
        $imageUrl = $poster !== null ? $this->posterUrl($poster) : '';

        $content = '<p><strong>Provider:</strong> ' . e($providerName) . '<br>';
        $content .= '<strong>Media:</strong> ' . e($media) . '<br>';

        if ($badge !== '') {
            $content .= '<strong>Type:</strong> Series<br>';
            $content .= '<strong>Season:</strong> ' . e($badge) . '<br>';
        } else {
            $content .= '<strong>Type:</strong> Movie<br>';
        }

        $content .= '</p>';

        if ($imageUrl !== '') {
            $content .= '<p><a href="' . e($uri) . '"><img src="' . e($imageUrl) . '" alt="' . e($media) . '" style="' . self::POSTER_STYLE . '"></a></p>';
        }

        $itemTitle = match (true) {
            $providerName !== '' && $media !== '' => $providerName . ' - ' . $media,
            $media !== '' => $media,
            default => $providerName,
        };

        return [
            'title' => $itemTitle,
            'uri' => $uri,
            'uid' => $providerName . '|' . $uri,
            'content' => $content,
        ];
    }
}
