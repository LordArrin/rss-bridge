<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function strip_invisible_unicode;
use function urljoin;

final class GithubTrendingBridge extends BridgeAbstract
{
    public const NAME = 'GitHub Trending';
    public const URI = 'https://github.com/trending';
    public const DESCRIPTION = 'Trending repositories on GitHub, filterable by programming language, spoken language and date range';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 43200;

    public const PARAMETERS = [
        'By language' => [
            'language' => [
                'name' => 'Programming language',
                'type' => 'text',
                'exampleValue' => 'PHP',
                'title' => 'Language name as shown on GitHub Trending (e.g. PHP, C#, C++, Rust). Leave empty for all languages.',
            ],
        ],
        'global' => [
            'date_range' => [
                'name' => 'Date range',
                'type' => 'list',
                'values' => [
                    'Today' => 'daily',
                    'This week' => 'weekly',
                    'This month' => 'monthly',
                ],
                'defaultValue' => 'daily',
            ],
            'spokenLanguage' => [
                'name' => 'Spoken language',
                'type' => 'list',
                'values' => [
                    'Any' => '',
                    'Abkhazian' => 'ab',
                    'Afar' => 'aa',
                    'Afrikaans' => 'af',
                    'Akan' => 'ak',
                    'Albanian' => 'sq',
                    'Amharic' => 'am',
                    'Arabic' => 'ar',
                    'Aragonese' => 'an',
                    'Armenian' => 'hy',
                    'Assamese' => 'as',
                    'Avaric' => 'av',
                    'Avestan' => 'ae',
                    'Aymara' => 'ay',
                    'Azerbaijani' => 'az',
                    'Bambara' => 'bm',
                    'Bashkir' => 'ba',
                    'Basque' => 'eu',
                    'Belarusian' => 'be',
                    'Bengali' => 'bn',
                    'Bihari languages' => 'bh',
                    'Bislama' => 'bi',
                    'Bosnian' => 'bs',
                    'Breton' => 'br',
                    'Bulgarian' => 'bg',
                    'Burmese' => 'my',
                    'Catalan, Valencian' => 'ca',
                    'Chamorro' => 'ch',
                    'Chechen' => 'ce',
                    'Chichewa, Chewa, Nyanja' => 'ny',
                    'Chinese' => 'zh',
                    'Chuvash' => 'cv',
                    'Cornish' => 'kw',
                    'Corsican' => 'co',
                    'Cree' => 'cr',
                    'Croatian' => 'hr',
                    'Czech' => 'cs',
                    'Danish' => 'da',
                    'Divehi, Dhivehi, Maldivian' => 'dv',
                    'Dutch, Flemish' => 'nl',
                    'Dzongkha' => 'dz',
                    'English' => 'en',
                    'Esperanto' => 'eo',
                    'Estonian' => 'et',
                    'Ewe' => 'ee',
                    'Faroese' => 'fo',
                    'Fijian' => 'fj',
                    'Finnish' => 'fi',
                    'French' => 'fr',
                    'Fulah' => 'ff',
                    'Galician' => 'gl',
                    'Georgian' => 'ka',
                    'German' => 'de',
                    'Greek, Modern' => 'el',
                    'Guarani' => 'gn',
                    'Gujarati' => 'gu',
                    'Haitian, Haitian Creole' => 'ht',
                    'Hausa' => 'ha',
                    'Hebrew' => 'he',
                    'Herero' => 'hz',
                    'Hindi' => 'hi',
                    'Hiri Motu' => 'ho',
                    'Hungarian' => 'hu',
                    'Interlingua' => 'ia',
                    'Indonesian' => 'id',
                    'Interlingue, Occidental' => 'ie',
                    'Irish' => 'ga',
                    'Igbo' => 'ig',
                    'Inupiaq' => 'ik',
                    'Ido' => 'io',
                    'Icelandic' => 'is',
                    'Italian' => 'it',
                    'Inuktitut' => 'iu',
                    'Japanese' => 'ja',
                    'Javanese' => 'jv',
                    'Kalaallisut, Greenlandic' => 'kl',
                    'Kannada' => 'kn',
                    'Kanuri' => 'kr',
                    'Kashmiri' => 'ks',
                    'Kazakh' => 'kk',
                    'Central Khmer' => 'km',
                    'Kikuyu, Gikuyu' => 'ki',
                    'Kinyarwanda' => 'rw',
                    'Kirghiz, Kyrgyz' => 'ky',
                    'Komi' => 'kv',
                    'Kongo' => 'kg',
                    'Korean' => 'ko',
                    'Kurdish' => 'ku',
                    'Kuanyama, Kwanyama' => 'kj',
                    'Latin' => 'la',
                    'Luxembourgish, Letzeburgesch' => 'lb',
                    'Ganda' => 'lg',
                    'Limburgan, Limburger, Limburgish' => 'li',
                    'Lingala' => 'ln',
                    'Lao' => 'lo',
                    'Lithuanian' => 'lt',
                    'Luba-Katanga' => 'lu',
                    'Latvian' => 'lv',
                    'Manx' => 'gv',
                    'Macedonian' => 'mk',
                    'Malagasy' => 'mg',
                    'Malay' => 'ms',
                    'Malayalam' => 'ml',
                    'Maltese' => 'mt',
                    'Maori' => 'mi',
                    'Marathi' => 'mr',
                    'Marshallese' => 'mh',
                    'Mongolian' => 'mn',
                    'Nauru' => 'na',
                    'Navajo, Navaho' => 'nv',
                    'North Ndebele' => 'nd',
                    'Nepali' => 'ne',
                    'Ndonga' => 'ng',
                    'Norwegian Bokmål' => 'nb',
                    'Norwegian Nynorsk' => 'nn',
                    'Norwegian' => 'no',
                    'Sichuan Yi, Nuosu' => 'ii',
                    'South Ndebele' => 'nr',
                    'Occitan' => 'oc',
                    'Ojibwa' => 'oj',
                    'Church Slavic, Old Slavonic' => 'cu',
                    'Oromo' => 'om',
                    'Oriya' => 'or',
                    'Ossetian, Ossetic' => 'os',
                    'Punjabi, Panjabi' => 'pa',
                    'Pali' => 'pi',
                    'Persian' => 'fa',
                    'Polish' => 'pl',
                    'Pashto, Pushto' => 'ps',
                    'Portuguese' => 'pt',
                    'Quechua' => 'qu',
                    'Romansh' => 'rm',
                    'Rundi' => 'rn',
                    'Romanian, Moldavian, Moldovan' => 'ro',
                    'Russian' => 'ru',
                    'Sanskrit' => 'sa',
                    'Sardinian' => 'sc',
                    'Sindhi' => 'sd',
                    'Northern Sami' => 'se',
                    'Samoan' => 'sm',
                    'Sango' => 'sg',
                    'Serbian' => 'sr',
                    'Gaelic, Scottish Gaelic' => 'gd',
                    'Shona' => 'sn',
                    'Sinhala, Sinhalese' => 'si',
                    'Slovak' => 'sk',
                    'Slovenian' => 'sl',
                    'Somali' => 'so',
                    'Southern Sotho' => 'st',
                    'Spanish, Castilian' => 'es',
                    'Sundanese' => 'su',
                    'Swahili' => 'sw',
                    'Swati' => 'ss',
                    'Swedish' => 'sv',
                    'Tamil' => 'ta',
                    'Telugu' => 'te',
                    'Tajik' => 'tg',
                    'Thai' => 'th',
                    'Tigrinya' => 'ti',
                    'Tibetan' => 'bo',
                    'Turkmen' => 'tk',
                    'Tagalog' => 'tl',
                    'Tswana' => 'tn',
                    'Tonga (Tonga Islands)' => 'to',
                    'Turkish' => 'tr',
                    'Tsonga' => 'ts',
                    'Tatar' => 'tt',
                    'Twi' => 'tw',
                    'Tahitian' => 'ty',
                    'Uighur, Uyghur' => 'ug',
                    'Ukrainian' => 'uk',
                    'Urdu' => 'ur',
                    'Uzbek' => 'uz',
                    'Venda' => 've',
                    'Vietnamese' => 'vi',
                    'Volapük' => 'vo',
                    'Walloon' => 'wa',
                    'Welsh' => 'cy',
                    'Wolof' => 'wo',
                    'Western Frisian' => 'fy',
                    'Xhosa' => 'xh',
                    'Yiddish' => 'yi',
                    'Yoruba' => 'yo',
                    'Zhuang, Chuang' => 'za',
                    'Zulu' => 'zu',
                ],
                'defaultValue' => '',
            ],
            'limit' => self::LIMIT,
        ],
    ];

    public function collectData(): void
    {
        $limit = max(1, (int) ($this->getInput('limit') ?? 25));
        $dom = getSimpleHTMLDOM($this->buildUrl());

        $count = 0;
        foreach ($dom->querySelectorAll('article.Box-row') as $row) {
            if ($count >= $limit) {
                break;
            }

            $link = $row->querySelector('h2 a');
            if ($link === null) {
                continue;
            }

            $href = $link->getAttribute('href') ?? '';
            if ($href === '') {
                continue;
            }

            $repo = trim($href, '/');
            $description = strip_invisible_unicode(trim($row->querySelector('p')->textContent ?? ''));
            $language = trim($row->querySelector('[itemprop="programmingLanguage"]')->textContent ?? '');
            $stars = trim($row->querySelector('a[href$="/stargazers"]')->textContent ?? '');
            $forks = trim($row->querySelector('a[href$="/forks"]')->textContent ?? '');

            $meta = [];
            if ($language !== '') {
                $meta[] = $language;
            }
            if ($stars !== '') {
                $meta[] = $stars . ' stars';
            }
            if ($forks !== '') {
                $meta[] = $forks . ' forks';
            }
            $trend = $this->trendStars($row);
            if ($trend !== '') {
                $meta[] = $trend;
            }

            $content = '';
            if ($description !== '') {
                $content .= '<p>' . e($description) . '</p>';
            }
            if ($meta !== []) {
                $content .= '<p>' . e(implode(' · ', $meta)) . '</p>';
            }

            $this->items[] = [
                'title' => $repo,
                'uri' => urljoin(self::URI, $href),
                'content' => $content,
                'uid' => $repo,
                'categories' => $language !== '' ? [$language] : [],
            ];
            $count++;
        }

        if ($this->items === []) {
            throwServerException('No trending repositories found. GitHub may have changed its layout.');
        }
    }

    public function getName(): string
    {
        $language = trim((string) $this->getInput('language'));
        return $language !== '' ? self::NAME . ': ' . $language : self::NAME;
    }

    public function getURI(): string
    {
        return $this->buildUrl();
    }

    private function buildUrl(): string
    {
        $url = self::URI;
        $language = $this->languageSlug((string) $this->getInput('language'));
        if ($language !== '') {
            $url .= '/' . $language;
        }

        $since = match ((string) $this->getInput('date_range')) {
            'weekly' => 'weekly',
            'monthly' => 'monthly',
            default => 'daily',
        };

        $query = ['since' => $since];
        $spoken = (string) $this->getInput('spokenLanguage');
        if ($spoken !== '') {
            $query['spoken_language_code'] = $spoken;
        }

        return $url . '?' . http_build_query($query);
    }

    private function languageSlug(string $language): string
    {
        $language = trim($language);
        if ($language === '') {
            return '';
        }

        $slug = str_replace(' ', '-', mb_strtolower($language));
        $slug = str_replace('#', '%23', $slug);

        return $slug === 'unknown-languages' ? 'unknown' : $slug;
    }

    private function trendStars(\Dom\Element $row): string
    {
        foreach ($row->querySelectorAll('span') as $span) {
            $text = trim($span->textContent ?? '');
            if (preg_match('/^[\d,]+ stars (?:today|this week|this month)$/', $text) === 1) {
                return $text;
            }
        }

        return '';
    }
}
