<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function extractFromDelimiters;
use function strip_invisible_unicode;
use function urljoin;

final class AppleUpdatesBridge extends BridgeAbstract
{
    public const NAME = 'Apple Updates';
    public const URI = 'https://www.apple.com/';
    public const DESCRIPTION = 'Apple security releases and App Store application version updates';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string SECURITY_PAGE_URL = 'https://support.apple.com/%s/100100';
    private const string DEFAULT_LOCALE = 'en-us';
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int DEFAULT_LIMIT = 20;
    private const int MAX_LIMIT = 400;

    private const string SERVER_DATA_TAG = '<script type="application/json" id="serialized-server-data">';
    private const string APCU_KEY_PREFIX = 'AppleUpdatesBridge_months_';
    private const int MONTH_MAP_TTL = 2592000;
    private const int YEAR_GRACE_S = 172800;

    private const array UNIT_EXACT = [
        's' => 1,
        'm' => 60,
        'h' => 3600,
        'd' => 86400,
        'w' => 604800,
        'y' => 31536000,
    ];

    private const array UNIT_PREFIX = [
        'second' => 1, 'sec' => 1, 'sek' => 1, 'seg' => 1, 'сек' => 1, 'detik' => 1,
        'minute' => 60, 'min' => 60, 'мин' => 60, 'хв' => 60, 'menit' => 60, 'นาที' => 60,
        'hour' => 3600, 'hr' => 3600, 'std' => 3600, 'heure' => 3600, 'hora' => 3600, 'ore' => 3600,
        'uur' => 3600, 'tim' => 3600, 'godz' => 3600, 'óra' => 3600, 'saat' => 3600, 'час' => 3600,
        'ч' => 3600, 'jam' => 3600, 'giờ' => 3600, 'ชั่วโมง' => 3600, '시간' => 3600, 'ساعة' => 3600,
        'day' => 86400, 'tag' => 86400, 'día' => 86400, 'dia' => 86400, 'jour' => 86400,
        'giorn' => 86400, 'dag' => 86400, 'päiv' => 86400, 'dni' => 86400, 'dní' => 86400,
        'dny' => 86400, 'nap' => 86400, 'zil' => 86400, 'gün' => 86400, 'ημέρ' => 86400,
        'дн' => 86400, 'hari' => 86400, 'ngày' => 86400, 'วัน' => 86400, '일' => 86400,
        '天' => 86400, '日' => 86400, 'يوم' => 86400, 'יום' => 86400,
        'week' => 604800, 'wk' => 604800, 'woche' => 604800, 'semana' => 604800,
        'semaine' => 604800, 'settimana' => 604800, 'vecka' => 604800, 'uke' => 604800,
        'uge' => 604800, 'viikko' => 604800, 'tydz' => 604800, 'нед' => 604800, 'тиж' => 604800,
        'minggu' => 604800, 'tuần' => 604800, 'สัปดาห์' => 604800, '주' => 604800, '週' => 604800, '周' => 604800,
        'month' => 2592000, 'mo' => 2592000, 'monat' => 2592000, 'mes' => 2592000,
        'mese' => 2592000, 'мес' => 2592000, 'bulan' => 2592000, 'tháng' => 2592000,
        'เดือน' => 2592000, '개월' => 2592000, 'ヶ月' => 2592000, 'か月' => 2592000,
        'year' => 31536000, 'yr' => 31536000, 'jahr' => 31536000, 'año' => 31536000,
        'ano' => 31536000, 'anno' => 31536000, 'an' => 31536000, 'yıl' => 31536000,
        'год' => 31536000, 'лет' => 31536000, 'г' => 31536000, 'tahun' => 31536000,
        'năm' => 31536000, 'ปี' => 31536000, '년' => 31536000, '年' => 31536000,
    ];

    private const array DAY_WORDS = [
        'today' => 0, 'сегодня' => 0, 'heute' => 0, 'hoy' => 0, 'oggi' => 0, 'hoje' => 0,
        'vandaag' => 0, 'dzisiaj' => 0, 'bugün' => 0, 'сьогодні' => 0, 'aujourd' => 0,
        '今日' => 0, '今天' => 0, '오늘' => 0,
        'yesterday' => 1, 'вчера' => 1, 'gestern' => 1, 'hier' => 1, 'ayer' => 1, 'ieri' => 1,
        'ontem' => 1, 'gisteren' => 1, 'wczoraj' => 1, 'dün' => 1, 'вчора' => 1,
        '昨日' => 1, '昨天' => 1, '어제' => 1,
    ];

    public const PARAMETERS = [
        'Security Releases' => [
            'locale' => [
                'name' => 'Language',
                'type' => 'list',
                'values' => [
                    'Arabic' => 'ar-sa',
                    'Chinese (Simplified)' => 'zh-cn',
                    'Chinese (Traditional)' => 'zh-tw',
                    'Chinese (Hong Kong)' => 'zh-hk',
                    'Croatian' => 'hr-hr',
                    'Czech' => 'cs-cz',
                    'Danish' => 'da-dk',
                    'Dutch' => 'nl-nl',
                    'English' => 'en-us',
                    'Finnish' => 'fi-fi',
                    'French' => 'fr-fr',
                    'French (Canada)' => 'fr-ca',
                    'German' => 'de-de',
                    'Greek' => 'el-gr',
                    'Hebrew' => 'he-il',
                    'Hungarian' => 'hu-hu',
                    'Indonesian' => 'id-id',
                    'Italian' => 'it-it',
                    'Japanese' => 'ja-jp',
                    'Korean' => 'ko-kr',
                    'Norwegian' => 'no-no',
                    'Polish' => 'pl-pl',
                    'Portuguese (Brazil)' => 'pt-br',
                    'Portuguese (Portugal)' => 'pt-pt',
                    'Romanian' => 'ro-ro',
                    'Russian' => 'ru-ru',
                    'Slovak' => 'sk-sk',
                    'Spanish' => 'es-es',
                    'Swedish' => 'sv-se',
                    'Thai' => 'th-th',
                    'Turkish' => 'tr-tr',
                    'Ukrainian' => 'uk-ua',
                ],
                'defaultValue' => self::DEFAULT_LOCALE,
                'title' => 'Language of the release names, device lists and dates',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of releases to return (newest first)',
            ],
        ],
        'App Store' => [
            'id' => [
                'name' => 'Application ID',
                'type' => 'text',
                'required' => true,
                'exampleValue' => '310633997',
            ],
            'country' => [
                'name' => 'Store Country',
                'type' => 'list',
                'values' => [
                    'United States' => 'US',
                    'Canada' => 'CA',
                    'United Kingdom' => 'UK',
                    'Australia' => 'AU',
                    'New Zealand' => 'NZ',
                    'Ireland' => 'IE',

                    'Germany' => 'DE',
                    'France' => 'FR',
                    'Italy' => 'IT',
                    'Spain' => 'ES',
                    'Portugal' => 'PT',
                    'Netherlands' => 'NL',
                    'Belgium (NL)' => 'BENL',
                    'Belgium (FR)' => 'BEFR',
                    'Switzerland' => 'CH',
                    'Austria' => 'AT',

                    'Sweden' => 'SE',
                    'Norway' => 'NO',
                    'Denmark' => 'DK',
                    'Finland' => 'FI',

                    'Poland' => 'PL',
                    'Czech Republic' => 'CZ',
                    'Hungary' => 'HU',
                    'Romania' => 'RO',
                    'Greece' => 'GR',

                    'Russia' => 'RU',
                    'Ukraine' => 'UA',
                    'Belarus' => 'BY',
                    'Kazakhstan' => 'KZ',
                    'Armenia' => 'AM',
                    'Azerbaijan' => 'AZ',
                    'Georgia' => 'GE',
                    'Moldova' => 'MD',
                    'Uzbekistan' => 'UZ',
                    'Kyrgyzstan' => 'KG',

                    'Japan' => 'JP',
                    'China' => 'CN',
                    'South Korea' => 'KR',
                    'Singapore' => 'SG',
                    'Hong Kong' => 'HK',
                    'Taiwan' => 'TW',
                    'Malaysia' => 'MY',
                    'Thailand' => 'TH',
                    'Philippines' => 'PH',
                    'Vietnam' => 'VN',
                    'Indonesia' => 'ID',
                    'India' => 'IN',

                    'Saudi Arabia' => 'SA',
                    'United Arab Emirates' => 'AE',
                    'Israel' => 'IL',
                    'Turkey' => 'TR',

                    'Mexico' => 'MX',
                    'Brazil' => 'BR',
                    'Argentina' => 'AR',
                    'Chile' => 'CL',
                    'Colombia' => 'CO',
                    'Peru' => 'PE',

                    'South Africa' => 'ZA',
                ],
                'defaultValue' => 'US',
            ],
        ],
        'global' => [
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
        ],
    ];

    private ?string $appName = null;
    private ?string $authorName = null;
    private string $htmlUrl = '';
    private string $appLocale = 'en_US';
    private mixed $lookupData = null;
    private bool $lookupDone = false;

    public function getName(): string
    {
        if ($this->queriedContext === 'App Store') {
            return $this->appName ?? self::NAME;
        }

        return 'Apple Security Releases';
    }

    public function getURI(): string
    {
        if ($this->queriedContext === 'App Store') {
            return $this->makeHtmlUrl();
        }

        return sprintf(self::SECURITY_PAGE_URL, $this->getLocale());
    }

    public function collectData(): void
    {
        if ($this->queriedContext === 'App Store') {
            $this->collectAppStore();
            return;
        }

        $this->collectSecurityReleases();
    }

    private function collectSecurityReleases(): void
    {
        $locale = $this->getLocale();
        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, self::MAX_LIMIT);
        $url = sprintf(self::SECURITY_PAGE_URL, $locale);

        $dom = $this->fetchDom($url);
        $table = $dom->querySelector('table');
        if ($table === null) {
            throwServerException('Could not find the security releases table. The page layout may have changed.');
        }

        $count = 0;
        foreach ($table->querySelectorAll('tr') as $row) {
            if ($count >= $limit) {
                break;
            }

            $anchor = $row->querySelector('td a');
            if ($anchor === null) {
                continue;
            }

            $name = strip_invisible_unicode(trim($anchor->textContent ?? ''));
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($name === '' || $href === '') {
                continue;
            }

            $cells = $row->querySelectorAll('td');
            if ($cells->length < 3) {
                continue;
            }

            $availableFor = strip_invisible_unicode(trim($cells->item(1)->textContent ?? ''));
            $dateText = trim($cells->item(2)->textContent ?? '');

            $uri = urljoin($url, $href);
            $timestamp = $this->parseReleaseDate($dateText, $locale);
            $uid = preg_match('#/(\d+)/?$#', $uri, $match) === 1 ? $match[1] : $uri;

            $item = [
                'title' => $name,
                'uri' => $uri,
                'uid' => $uid,
                'content' => '<p>' . e($availableFor !== '' ? $availableFor : $name) . '</p>',
            ];
            if ($timestamp !== null) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
            $count++;
        }

        if ($this->items === []) {
            throwServerException('No security releases found. The page layout may have changed.');
        }
    }

    private function getLocale(): string
    {
        $locale = strtolower(trim((string) $this->getInput('locale')));

        return preg_match('/^[a-z]{2}-[a-z]{2}$/', $locale) === 1 ? $locale : self::DEFAULT_LOCALE;
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    private function fetchDom(string $url): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }

        return getProtectedSimpleHTMLDOM($url, $profile, ['timeout' => self::PROXY_TIMEOUT_MS]);
    }

    private function fetchContents(string $url): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url);
        }

        return getProtectedContents($url, $profile, ['timeout' => self::PROXY_TIMEOUT_MS]);
    }

    private function parseReleaseDate(string $text, string $locale): ?int
    {
        $text = trim(preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return null;
        }

        $cjk = $this->cjkTimestamp($text);
        if ($cjk !== null) {
            return $cjk;
        }

        $map = $this->monthNames(str_replace('-', '_', $locale));
        if (is_array($map) === false) {
            return null;
        }

        $haystack = $this->normalizeMonthText($text);
        $month = 0;
        foreach ($map as $name => $number) {
            if (is_string($name) === true && is_int($number) === true && str_contains($haystack, $name) === true) {
                $month = $number;
                break;
            }
        }
        if ($month === 0) {
            return null;
        }

        $numbers = [];
        if (preg_match_all('/\d+/u', $text, $matches) !== false) {
            $numbers = $matches[0];
        }

        $day = 0;
        $year = 0;
        foreach ($numbers as $number) {
            $value = (int) $number;
            if ($year === 0 && strlen($number) === 4) {
                $year = $value;
                continue;
            }
            if ($day === 0 && $value >= 1 && $value <= 31) {
                $day = $value;
            }
        }

        if ($day === 0) {
            return null;
        }

        return $this->datedTimestamp($year, $month, $day);
    }

    private function collectAppStore(): void
    {
        $data = $this->getAppData();
        $this->extractAppDetails($data);

        if ($this->collectVersions($data, $this->appUrl()) === 0) {
            throwServerException('No version history found. The site may have changed its layout or the app has no updates.');
        }
    }

    private function makeHtmlUrl(): string
    {
        $id = (string) $this->getInput('id');
        $country = strtolower((string) $this->getInput('country'));

        return sprintf('https://apps.apple.com/%s/app/id%s', $country, $id);
    }

    private function appUrl(): string
    {
        if ($this->htmlUrl === '') {
            $this->htmlUrl = $this->resolveHtmlUrl();
        }

        return $this->htmlUrl;
    }

    private function lookup(): mixed
    {
        if ($this->lookupDone === false) {
            $this->lookupDone = true;
            $id = (string) $this->getInput('id');
            $country = strtolower((string) $this->getInput('country'));
            $url = sprintf('https://itunes.apple.com/lookup?id=%s&country=%s', urlencode($id), urlencode($country));

            try {
                $this->lookupData = Json::decode($this->fetchContents($url));
            } catch (\Throwable $e) {
                $this->logger?->info(sprintf('Apple App Store lookup for id %s failed: %s', $id, $e->getMessage()));
            }
        }

        return $this->lookupData;
    }

    private function resolveHtmlUrl(): string
    {
        $id = (string) $this->getInput('id');
        $json = $this->lookup();
        $url = $json['results'][0]['trackViewUrl'] ?? null;

        if (is_string($url) === true && $url !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false) {
            $parts = parse_url($url);

            if (
                is_array($parts) === true
                && isset($parts['scheme'], $parts['host'], $parts['path']) === true
                && $parts['host'] === 'apps.apple.com'
                && str_contains($parts['path'], '/id' . $id) === true
            ) {
                return $parts['scheme'] . '://' . $parts['host'] . $parts['path'];
            }
        }

        return $this->makeHtmlUrl();
    }

    private function currentVersion(): string
    {
        $json = $this->lookup();
        $version = $json['results'][0]['version'] ?? null;

        return is_string($version) === true ? $version : '';
    }

    private function anchorTimestamp(): ?int
    {
        $json = $this->lookup();
        $date = $json['results'][0]['currentVersionReleaseDate'] ?? null;

        if (is_string($date) === false || $date === '') {
            return null;
        }

        $timestamp = strtotime($date);

        return $timestamp !== false ? $timestamp : null;
    }

    private function getAppData(): mixed
    {
        $content = $this->fetchContents($this->appUrl());

        if (preg_match('/<html[^>]*\blang="([^"]+)"/i', $content, $langMatch) === 1) {
            $this->appLocale = str_replace('-', '_', $langMatch[1]);
        }

        $raw = extractFromDelimiters($content, self::SERVER_DATA_TAG, '</script>');
        if ($raw === false) {
            throwServerException('Failed to locate serialized server data in HTML page');
        }
        if ($raw === '') {
            throwServerException('Failed to locate end of serialized server data');
        }

        try {
            $json = Json::decode(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        } catch (\JsonException $e) {
            throwServerException('Failed to parse serialized server data: ' . $e->getMessage());
        }

        if (is_array($json) === false) {
            throwServerException('Failed to parse serialized server data');
        }

        if (isset($json['data']) === false || is_array($json['data']) === false || $json['data'] === []) {
            throwServerException('No app data found in serialized server data');
        }

        return $json['data'][0]['data'] ?? $json['data'][0] ?? null;
    }

    private function extractAppDetails(mixed $data): void
    {
        if (isset($data['lockup']) === true) {
            $this->appName = $this->stringOrNull($data['lockup']['title'] ?? null);
            $this->authorName = $this->stringOrNull($data['developerAction']['title'] ?? $data['lockup']['developerTagline'] ?? null);
            return;
        }

        if (isset($data['title']) === true) {
            $this->appName = $this->stringOrNull($data['title']);
            $this->authorName = $this->stringOrNull($data['developerAction']['title'] ?? $data['lockup']['developerTagline'] ?? null);
            return;
        }

        if (isset($data['attributes']) === true) {
            $this->appName = $this->stringOrNull($data['attributes']['name'] ?? null);
            $this->authorName = $this->stringOrNull($data['attributes']['artistName'] ?? null);
            return;
        }

        $this->appName = sprintf('App %s', (string) $this->getInput('id'));
        $this->authorName = 'Unknown Developer';
    }

    private function collectVersions(mixed $data, string $uri): int
    {
        $shelves = $data['shelfMapping']['mostRecentVersion']['seeAllAction']['pageData']['shelves'] ?? null;
        if (is_array($shelves) === false) {
            return 0;
        }

        $count = 0;

        foreach ($shelves as $shelf) {
            if (is_array($shelf) === false) {
                continue;
            }

            $entries = $shelf['items'] ?? null;
            if (is_array($entries) === false) {
                continue;
            }

            foreach ($entries as $entry) {
                if (is_array($entry) === false || ($entry['$kind'] ?? null) !== 'TitledParagraph') {
                    continue;
                }

                $version = (string) ($entry['primarySubtitle'] ?? 'Unknown Version');
                $releaseNotes = (string) ($entry['text'] ?? 'No release notes available');
                $releaseDate = (string) ($entry['secondarySubtitle'] ?? '');

                $contentHtml = nl2br(e($releaseNotes));
                if ($contentHtml === '') {
                    $contentHtml = 'No release notes available';
                }

                $item = [
                    'title' => $version,
                    'uri' => $uri,
                    'content' => $contentHtml,
                    'author' => $this->authorName,
                    'uid' => $version,
                ];

                $timestamp = $this->releaseTimestamp($releaseDate, $version);
                if ($timestamp !== null) {
                    $item['timestamp'] = $timestamp;
                }

                $this->items[] = $item;
                $count++;
            }
        }

        return $count;
    }

    private function releaseTimestamp(string $text, string $version): ?int
    {
        $current = $this->currentVersion();
        if ($version !== '' && $version === $current) {
            $anchor = $this->anchorTimestamp();
            if ($anchor !== null) {
                return $anchor;
            }
        }

        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $cjk = $this->cjkTimestamp($text);
        if ($cjk !== null) {
            return $cjk;
        }

        $month = $this->monthFromText($text);
        if ($month !== null) {
            $numbers = [];
            if (preg_match_all('/\d+/u', $text, $matches) !== false) {
                $numbers = $matches[0];
            }

            $day = 0;
            $year = 0;
            foreach ($numbers as $number) {
                $value = (int) $number;
                if ($year === 0 && strlen($number) === 4) {
                    $year = $value;
                    continue;
                }
                if ($day === 0 && $value >= 1 && $value <= 31) {
                    $day = $value;
                }
            }

            if ($day !== 0) {
                return $this->datedTimestamp($year, $month, $day);
            }
        }

        $relative = $this->relativeTimestamp($text);
        if ($relative !== null) {
            return $relative;
        }

        $fallback = strtotime($text);

        return $fallback !== false ? $fallback : null;
    }

    private function cjkTimestamp(string $text): ?int
    {
        if (preg_match('/(\d{4})\s*[年년]\s*(\d{1,2})\s*[月월]\s*(\d{1,2})/u', $text, $matches) === 1) {
            return $this->datedTimestamp((int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/(\d{1,2})\s*[月월]\s*(\d{1,2})\s*[日일]/u', $text, $matches) === 1) {
            return $this->datedTimestamp(0, (int) $matches[1], (int) $matches[2]);
        }

        return null;
    }

    private function relativeTimestamp(string $text): ?int
    {
        $lower = mb_strtolower($text, 'UTF-8');

        foreach (self::DAY_WORDS as $word => $days) {
            if (str_contains($lower, $word) === true) {
                return $this->midnight(time() - $days * 86400);
            }
        }

        if (preg_match('/(\d{1,4})\s*\.?\s*([^\s\d.,;:()\/-]+)/u', $text, $matches) !== 1) {
            return null;
        }

        $seconds = $this->unitSeconds($matches[2]);
        if ($seconds === null) {
            return null;
        }

        return $this->midnight(time() - (int) $matches[1] * $seconds);
    }

    private function unitSeconds(string $token): ?int
    {
        $unit = mb_strtolower(rtrim($token, '.'), 'UTF-8');
        if ($unit === '') {
            return null;
        }

        foreach (self::UNIT_EXACT as $name => $seconds) {
            if ($unit === $name) {
                return $seconds;
            }
        }

        if (mb_strlen($unit, 'UTF-8') < 2) {
            return null;
        }

        foreach (self::UNIT_PREFIX as $name => $seconds) {
            if (str_starts_with($unit, $name) === true) {
                return $seconds;
            }
        }

        return null;
    }

    private function monthFromText(string $text): ?int
    {
        $map = $this->monthNames($this->appLocale);
        if (is_array($map) === false) {
            return null;
        }

        $haystack = $this->normalizeMonthText($text);

        foreach ($map as $name => $number) {
            if (is_string($name) === true && is_int($number) === true && str_contains($haystack, $name) === true) {
                return $number;
            }
        }

        return null;
    }

    private function monthNames(string $locale): mixed
    {
        $cacheKey = self::APCU_KEY_PREFIX . $locale;
        $cached = apcu_fetch($cacheKey, $success);
        if ($success === true && is_array($cached) === true && $cached !== []) {
            return $cached;
        }

        $map = [];
        $locales = [$locale, 'en_US'];
        $patterns = ['d MMMM', 'd MMM', 'd LLLL', 'd LLL'];
        $utc = new \DateTimeZone('UTC');

        foreach ($locales as $loc) {
            foreach ($patterns as $pattern) {
                try {
                    $formatter = new \IntlDateFormatter($loc, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $utc, \IntlDateFormatter::GREGORIAN, $pattern);

                    for ($month = 1; $month <= 12; $month++) {
                        $date = \DateTimeImmutable::createFromFormat('!Y-n-j', '2026-' . $month . '-15', $utc);
                        if ($date === false) {
                            continue;
                        }

                        $formatted = $formatter->format($date->getTimestamp());
                        if (is_string($formatted) === false) {
                            continue;
                        }

                        $name = $this->normalizeMonthText(preg_replace('/\d+/u', '', $formatted) ?? '');
                        if (mb_strlen($name, 'UTF-8') < 2) {
                            continue;
                        }

                        $map[$name] = $month;
                    }
                } catch (\Throwable $e) {
                    $this->logger?->info(sprintf('Apple month names for %s unavailable: %s', $loc, $e->getMessage()));
                }
            }
        }

        if ($map === []) {
            return null;
        }

        uksort($map, static fn(string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
        apcu_store($cacheKey, $map, self::MONTH_MAP_TTL);

        return $map;
    }

    private function normalizeMonthText(string $text): string
    {
        $clean = str_replace(['.', ',', "\u{00A0}"], [' ', ' ', ' '], mb_strtolower($text, 'UTF-8'));

        return trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
    }

    private function datedTimestamp(int $year, int $month, int $day): ?int
    {
        if ($year !== 0) {
            return $this->utcTimestamp($year, $month, $day);
        }

        $currentYear = (int) gmdate('Y');
        $candidate = $this->utcTimestamp($currentYear, $month, $day);
        if ($candidate === null) {
            return null;
        }

        if ($candidate > time() + self::YEAR_GRACE_S) {
            return $this->utcTimestamp($currentYear - 1, $month, $day);
        }

        return $candidate;
    }

    private function utcTimestamp(int $year, int $month, int $day): ?int
    {
        if (checkdate($month, $day, $year) === false) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-n-j', $year . '-' . $month . '-' . $day, new \DateTimeZone('UTC'));

        return $date !== false ? $date->getTimestamp() : null;
    }

    private function midnight(int $timestamp): int
    {
        return $timestamp - ($timestamp % 86400);
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) === true ? $value : null;
    }
}
