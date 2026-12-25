<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function parseSrcsetLargestImageUrl;
use function strip_invisible_unicode;
use function urljoin;

final class PlayStationStoreBridge extends BridgeAbstract
{
    public const NAME = 'PlayStation Store';
    public const URI = 'https://store.playstation.com/';
    public const DESCRIPTION = 'PS Plus Monthly Games and PlayStation Store game prices';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'Monthly Games' => [],
        'Game Price' => [
            'id' => [
                'name' => 'Concept or product ID',
                'type' => 'text',
                'exampleValue' => '10001538',
                'required' => true,
                'title' => 'ID from the store URL, e.g. 10001538 in /concept/10001538',
            ],
            'locale' => [
                'name' => 'Store locale',
                'type' => 'list',
                'values' => [
                    'Argentina (Spanish)' => 'es-ar',
                    'Australia (English)' => 'en-au',
                    'Austria (German)' => 'de-at',
                    'Bahrain (Arabic)' => 'ar-bh',
                    'Bahrain (English)' => 'en-bh',
                    'Belgium (Dutch)' => 'nl-be',
                    'Belgium (French)' => 'fr-be',
                    'Bolivia (Spanish)' => 'es-bo',
                    'Brazil (Portuguese)' => 'pt-br',
                    'Bulgaria (Bulgarian)' => 'bg-bg',
                    'Bulgaria (English)' => 'en-bg',
                    'Canada (English)' => 'en-ca',
                    'Canada (French)' => 'fr-ca',
                    'Chile (Spanish)' => 'es-cl',
                    'China (Simplified Chinese)' => 'zh-hans-cn',
                    'Colombia (Spanish)' => 'es-co',
                    'Costa Rica (Spanish)' => 'es-cr',
                    'Croatia (Croatian)' => 'hr-hr',
                    'Croatia (English)' => 'en-hr',
                    'Cyprus (English)' => 'en-cy',
                    'Czech Republic (Czech)' => 'cs-cz',
                    'Czech Republic (English)' => 'en-cz',
                    'Denmark (Danish)' => 'da-dk',
                    'Denmark (English)' => 'en-dk',
                    'Ecuador (Spanish)' => 'es-ec',
                    'El Salvador (Spanish)' => 'es-sv',
                    'Finland (English)' => 'en-fi',
                    'Finland (Finnish)' => 'fi-fi',
                    'France (French)' => 'fr-fr',
                    'Germany (German)' => 'de-de',
                    'Greece (English)' => 'en-gr',
                    'Greece (Greek)' => 'el-gr',
                    'Guatemala (Spanish)' => 'es-gt',
                    'Honduras (Spanish)' => 'es-hn',
                    'Hong Kong (English)' => 'en-hk',
                    'Hong Kong (Simplified Chinese)' => 'zh-hans-hk',
                    'Hong Kong (Traditional Chinese)' => 'zh-hant-hk',
                    'Hungary (English)' => 'en-hu',
                    'Hungary (Hungarian)' => 'hu-hu',
                    'Iceland (English)' => 'en-is',
                    'India (English)' => 'en-in',
                    'Indonesia (English)' => 'en-id',
                    'Ireland (English)' => 'en-ie',
                    'Israel (English)' => 'en-il',
                    'Israel (Hebrew)' => 'he-il',
                    'Italy (Italian)' => 'it-it',
                    'Japan (Japanese)' => 'ja-jp',
                    'Korea (Korean)' => 'ko-kr',
                    'Kuwait (Arabic)' => 'ar-kw',
                    'Kuwait (English)' => 'en-kw',
                    'Lebanon (Arabic)' => 'ar-lb',
                    'Lebanon (English)' => 'en-lb',
                    'Luxembourg (French)' => 'fr-lu',
                    'Luxembourg (German)' => 'de-lu',
                    'Malaysia (English)' => 'en-my',
                    'Malta (English)' => 'en-mt',
                    'Mexico (Spanish)' => 'es-mx',
                    'Netherlands (Dutch)' => 'nl-nl',
                    'New Zealand (English)' => 'en-nz',
                    'Nicaragua (Spanish)' => 'es-ni',
                    'Norway (English)' => 'en-no',
                    'Norway (Norwegian)' => 'nb-no',
                    'Oman (Arabic)' => 'ar-om',
                    'Oman (English)' => 'en-om',
                    'Panama (Spanish)' => 'es-pa',
                    'Paraguay (Spanish)' => 'es-py',
                    'Peru (Spanish)' => 'es-pe',
                    'Philippines (English)' => 'en-ph',
                    'Poland (English)' => 'en-pl',
                    'Poland (Polish)' => 'pl-pl',
                    'Portugal (Portuguese)' => 'pt-pt',
                    'Qatar (Arabic)' => 'ar-qa',
                    'Qatar (English)' => 'en-qa',
                    'Romania (English)' => 'en-ro',
                    'Romania (Romanian)' => 'ro-ro',
                    'Russia (Russian)' => 'ru-ru',
                    'Saudi Arabia (Arabic)' => 'ar-sa',
                    'Saudi Arabia (English)' => 'en-sa',
                    'Serbia (Serbian)' => 'sr-rs',
                    'Singapore (English)' => 'en-sg',
                    'Slovakia (English)' => 'en-sk',
                    'Slovakia (Slovak)' => 'sk-sk',
                    'Slovenia (English)' => 'en-si',
                    'Slovenia (Slovenian)' => 'sl-si',
                    'South Africa (English)' => 'en-za',
                    'Spain (Spanish)' => 'es-es',
                    'Sweden (English)' => 'en-se',
                    'Sweden (Swedish)' => 'sv-se',
                    'Switzerland (French)' => 'fr-ch',
                    'Switzerland (German)' => 'de-ch',
                    'Switzerland (Italian)' => 'it-ch',
                    'Taiwan (English)' => 'en-tw',
                    'Taiwan (Traditional Chinese)' => 'zh-hant-tw',
                    'Thailand (English)' => 'en-th',
                    'Thailand (Thai)' => 'th-th',
                    'Turkey (English)' => 'en-tr',
                    'Turkey (Turkish)' => 'tr-tr',
                    'Ukraine (Russian)' => 'ru-ua',
                    'Ukraine (Ukrainian)' => 'uk-ua',
                    'United Arab Emirates (Arabic)' => 'ar-ae',
                    'United Arab Emirates (English)' => 'en-ae',
                    'United Kingdom (English)' => 'en-gb',
                    'United States (English)' => 'en-us',
                    'Uruguay (Spanish)' => 'es-uy',
                    'Vietnam (English)' => 'en-vn',
                ],
                'defaultValue' => 'en-us',
            ],
        ],
        'global' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Trawl' => 'trawl',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_TRAWL_URL first',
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
                'title' => 'Download images and embed them as data URIs, so readers need no direct access to the PlayStation CDN. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const string MONTHLY_URL = 'https://www.playstation.com/en-sg/ps-plus/whats-new/';
    private const string STORE_URL = 'https://store.playstation.com/';
    private const string ID_PATTERN = '/^[\w-]+$/';
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int IMAGE_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const string IMAGE_STYLE = 'max-width:100%; height:auto; display:block; margin:8px 0';

    private string $feedName = '';
    private string $feedUri = '';
    private ?string $feedIcon = null;

    public function collectData(): void
    {
        if ($this->queriedContext === 'Game Price') {
            $this->collectPrice();
            return;
        }
        $this->collectMonthlyGames();
    }

    public function getName(): string
    {
        return $this->feedName !== '' ? $this->feedName : parent::getName();
    }

    public function getURI(): string
    {
        return $this->feedUri !== '' ? $this->feedUri : parent::getURI();
    }

    public function getIcon(): string
    {
        return $this->feedIcon ?? parent::getIcon();
    }

    private function getProfile(): string
    {
        return (string) $this->getInput('proxy') === 'trawl' ? 'trawl' : self::DEFAULT_PROXY_PROFILE;
    }

    private function shouldEmbedImages(): bool
    {
        return match ((string) $this->getInput('embed_images')) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== self::DEFAULT_PROXY_PROFILE,
        };
    }

    private function imageSrc(?string $image): ?string
    {
        if ($image === null) {
            return null;
        }
        return $this->shouldEmbedImages() === true ? $this->embedImage($image) : $image;
    }

    private function fetchDom(string $url): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }
        return getProtectedSimpleHTMLDOM($url, $profile, ['timeout' => self::PROXY_TIMEOUT_MS]);
    }

    private function collectMonthlyGames(): void
    {
        $dom = $this->fetchDom(self::MONTHLY_URL);
        $this->feedName = 'PlayStation Plus Monthly Games';
        $this->feedUri = self::MONTHLY_URL;

        $cards = $dom->querySelectorAll('.cmp-experiencefragment--wn-latest-monthly-games-content .box');
        if ($cards->length === 0) {
            $cards = $dom->querySelectorAll('#monthly-games .box--light');
        }

        foreach ($cards as $card) {
            $title = strip_invisible_unicode(trim($card->querySelector('h3')->textContent ?? ''));
            $href = $card->querySelector('a[href]')?->getAttribute('href') ?? '';
            if ($title === '' || $href === '') {
                continue;
            }
            $link = urljoin(self::MONTHLY_URL, $href);
            $image = $this->cardImage($card);

            $textNode = $card->querySelector('.txt-block__paragraph p, .body-text-block p, h3 + p');
            $text = trim(preg_replace('/\s+/u', ' ', $textNode->textContent ?? '') ?? '');

            $content = '';
            $src = $this->imageSrc($image);
            if ($src !== null) {
                $content .= '<img src="' . e($src) . '" alt="' . e($title) . '" style="' . self::IMAGE_STYLE . '">';
            }
            if ($text !== '') {
                $content .= '<p>' . e($text) . '</p>';
            }

            $this->items[] = [
                'title' => $title,
                'uri' => $link,
                'content' => $content,
                'uid' => $link,
            ];
            if ($this->feedIcon === null && $image !== null) {
                $this->feedIcon = $image;
            }
        }

        if ($this->items === []) {
            throwServerException('No monthly games found. The page layout may have changed.');
        }
    }

    private function cardImage(\Dom\Element $card): ?string
    {
        $img = $card->querySelector('.media-block--image')?->getAttribute('data-src') ?? '';
        if ($img === '') {
            $srcset = $card->querySelector('.media-block__img source')?->getAttribute('srcset') ?? '';
            if ($srcset !== '') {
                $img = parseSrcsetLargestImageUrl($srcset) ?? '';
            }
        }
        if ($img === '') {
            $img = $card->querySelector('.media-block__img img')?->getAttribute('src') ?? '';
        }
        return $img !== '' ? urljoin(self::MONTHLY_URL, $img) : null;
    }

    private function collectPrice(): void
    {
        $id = (string) $this->getInput('id');
        $locale = (string) ($this->getInput('locale') ?? 'en-us');
        if (preg_match(self::ID_PATTERN, $id) === 0) {
            throwClientException('Game Price requires a valid concept or product ID from a PlayStation Store URL.');
        }

        $type = preg_match('/^\d+$/', $id) === 1 ? 'concept' : 'product';
        $link = self::STORE_URL . $locale . '/' . $type . '/' . $id;

        $dom = $this->fetchDom($link);
        $cache = $this->mergeApolloCache($dom);

        $targetKey = $type === 'concept' ? 'Concept:' . $id : 'Product:' . $id;
        $target = $cache[$targetKey] ?? [];
        $targetName = self::asString($target['name'] ?? null);
        if ($targetName === '') {
            throw new \HttpException(sprintf('The PlayStation Store has no %s %s in %s.', $type, $id, $locale), 404);
        }
        $this->feedName = $targetName . ' - PlayStation Store';
        $this->feedUri = $link;

        $ctas = [];
        foreach ($cache as $key => $entry) {
            if (str_starts_with($key, 'GameCTA:') === true) {
                $ctas[] = $entry;
            }
        }

        $productKeys = [];
        if ($type === 'concept') {
            $products = $target['products'] ?? [];
            if (is_array($products) === true) {
                foreach ($products as $ref) {
                    if (is_array($ref) === true) {
                        $refKey = self::asString($ref['__ref'] ?? null);
                        if ($refKey !== '') {
                            $productKeys[] = $refKey;
                        }
                    }
                }
            }
        } else {
            $productKeys[] = 'Product:' . $id;
        }

        foreach ($productKeys as $productKey) {
            $product = $cache[$productKey] ?? [];
            $item = $this->buildPriceItem($locale, $productKey, $product, $ctas);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwServerException('No purchasable editions with a price were found.');
        }
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function mergeApolloCache(\Dom\HTMLDocument $dom): array
    {
        $cache = [];
        foreach ($dom->querySelectorAll('script[id^="env:"]') as $script) {
            $json = $script->textContent;
            if (is_string($json) === false || $json === '') {
                continue;
            }
            try {
                $data = Json::decode($json);
            } catch (\JsonException) {
                continue;
            }
            if (is_array($data) === false || isset($data['cache']) === false || is_array($data['cache']) === false) {
                continue;
            }
            foreach ($data['cache'] as $key => $value) {
                if (is_string($key) === false || is_array($value) === false) {
                    continue;
                }
                $existing = $cache[$key] ?? [];
                $cache[$key] = array_merge($existing, $value);
            }
        }
        return $cache;
    }

    /**
     * @param array<mixed> $product
     * @param list<array<mixed>> $ctas
     * @return array<string, mixed>|null
     */
    private function buildPriceItem(string $locale, string $productKey, array $product, array $ctas): ?array
    {
        $name = self::asString($product['name'] ?? null);
        if ($name === '') {
            return null;
        }

        $skuIds = [];
        $skus = $product['skus'] ?? [];
        if (is_array($skus) === true) {
            foreach ($skus as $skuRef) {
                if (is_array($skuRef) === true) {
                    $ref = self::asString($skuRef['__ref'] ?? null);
                    if ($ref !== '') {
                        $skuIds[] = str_replace('Sku:', '', $ref);
                    }
                }
            }
        }

        $cta = $this->findPurchaseCta($ctas, $skuIds);
        if ($cta === null) {
            return null;
        }
        $price = $cta['price'] ?? [];
        if (is_array($price) === false) {
            return null;
        }
        $basePrice = self::asString($price['basePrice'] ?? null);
        $discountedPrice = self::asString($price['discountedPrice'] ?? null);
        if ($discountedPrice === '') {
            return null;
        }
        $endTime = self::asString($price['endTime'] ?? null);
        $endTs = $endTime !== '' && ctype_digit($endTime) === true ? intdiv((int) $endTime, 1000) : null;

        $local = $cta['local'] ?? [];
        if (is_array($local) === false) {
            $local = [];
        }

        $image = $this->productImage($product);
        if ($this->feedIcon === null && $image !== null) {
            $this->feedIcon = $image;
        }
        $imageSrc = $this->imageSrc($image);

        $productId = str_replace('Product:', '', $productKey);
        $productLink = self::STORE_URL . $locale . '/product/' . $productId;

        $item = [
            'title' => strip_invisible_unicode($name) . ' ' . $discountedPrice,
            'uri' => $productLink,
            'content' => $this->renderPriceDescription($product, $price, $local, $imageSrc, $endTs),
            'uid' => $productLink . '#' . $basePrice . '-' . $discountedPrice . '-' . $endTime,
        ];
        if ($endTs !== null) {
            $item['timestamp'] = $endTs;
        }
        return $item;
    }

    /**
     * @param list<array<mixed>> $ctas
     * @param list<string> $skuIds
     * @return array<mixed>|null
     */
    private function findPurchaseCta(array $ctas, array $skuIds): ?array
    {
        foreach ($ctas as $cta) {
            $meta = $cta['meta'] ?? [];
            $upSell = is_array($meta) === true ? self::asString($meta['upSellService'] ?? null) : '';
            if ($upSell !== 'NONE') {
                continue;
            }
            $skuId = $this->ctaSkuId($cta);
            if ($skuId !== '' && in_array($skuId, $skuIds, true) === true) {
                return $cta;
            }
        }
        return null;
    }

    /**
     * @param array<mixed> $cta
     */
    private function ctaSkuId(array $cta): string
    {
        $action = $cta['action'] ?? [];
        if (is_array($action) === false) {
            return '';
        }
        $params = $action['param'] ?? [];
        if (is_array($params) === false) {
            return '';
        }
        foreach ($params as $param) {
            if (is_array($param) === true && self::asString($param['name'] ?? null) === 'skuId') {
                return self::asString($param['value'] ?? null);
            }
        }
        return '';
    }

    /**
     * @param array<mixed> $product
     */
    private function productImage(array $product): ?string
    {
        $media = $product['media'] ?? [];
        if (is_array($media) === false) {
            return null;
        }
        $fallback = null;
        foreach ($media as $m) {
            if (is_array($m) === false) {
                continue;
            }
            $role = self::asString($m['role'] ?? null);
            $url = self::asString($m['url'] ?? null);
            if ($url === '') {
                continue;
            }
            if ($role === 'EDITION_KEY_ART') {
                return $url;
            }
            if ($role === 'MASTER' && $fallback === null) {
                $fallback = $url;
            }
        }
        return $fallback;
    }

    /**
     * @param array<mixed> $product
     * @param array<mixed> $price
     * @param array<mixed> $local
     */
    private function renderPriceDescription(array $product, array $price, array $local, ?string $imageSrc, ?int $endTs): string
    {
        $html = '';
        if ($imageSrc !== null) {
            $html .= '<img src="' . e($imageSrc) . '" alt="" style="' . self::IMAGE_STYLE . '">';
        }

        $edition = '';
        $editionArr = $product['edition'] ?? [];
        if (is_array($editionArr) === true) {
            $edition = self::asString($editionArr['name'] ?? null);
        }
        $platforms = '';
        $platArr = $product['platforms'] ?? [];
        if (is_array($platArr) === true) {
            $parts = [];
            foreach ($platArr as $p) {
                $s = self::asString($p);
                if ($s !== '') {
                    $parts[] = $s;
                }
            }
            $platforms = implode(' / ', $parts);
        }
        $meta = $edition !== '' && $platforms !== '' ? $edition . ' · ' . $platforms : $edition . $platforms;
        if ($meta !== '') {
            $html .= '<p>' . e($meta) . '</p>';
        }

        $basePrice = self::asString($price['basePrice'] ?? null);
        $discountedPrice = self::asString($price['discountedPrice'] ?? null);
        $priceLine = e($discountedPrice);
        if ($basePrice !== '' && $basePrice !== $discountedPrice) {
            $badge = self::asString($local['discountBadgeText'] ?? null);
            $priceLine .= ' <s>' . e($basePrice) . '</s>' . ($badge !== '' ? ' ' . e($badge) : '');
        }
        $html .= '<p>' . $priceLine . '</p>';

        if ($endTs !== null) {
            $ends = new \DateTimeImmutable('@' . $endTs)->format('D, d M Y H:i:s');
            $html .= '<p>Offer ends ' . e($ends . ' GMT') . '</p>';
        }
        $lowest = self::asString($local['lowestRecentPrice'] ?? null);
        if ($lowest !== '') {
            $html .= '<p>' . e($lowest) . '</p>';
        }
        return $html;
    }

    private function embedImage(string $url): string
    {
        $profile = $this->getProfile();

        return media_embed_url_to_data_uri(
            $url,
            $this->cache,
            self::IMAGE_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    private static function asString(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }
}
