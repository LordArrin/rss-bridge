<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function urljoin;

final class NineteenHzBridge extends BridgeAbstract
{
    public const NAME = '19Hz';
    public const URI = 'https://19hz.info/';
    public const DESCRIPTION = 'Electronic music events by region and location.';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int LISTING_CACHE_TTL = 900;
    private const string APCU_KEY_PREFIX = 'NineteenHzBridge_';

    public const PARAMETERS = [
        '' => [
            'listing' => [
                'name' => 'Region and location',
                'type' => 'list',
                'defaultValue' => 'LosAngeles',
                'values' => [
                    'Los Angeles / Southern California' => [
                        'All locations' => 'LosAngeles',
                        'Los Angeles' => 'LosAngeles/Los Angeles',
                        'San Diego' => 'LosAngeles/San Diego',
                        'Inland Empire' => 'LosAngeles/inland bernardino riverside',
                    ],
                    'San Francisco Bay Area / Northern California' => [
                        'All locations' => 'BayArea',
                        'San Francisco' => 'BayArea/San Francisco',
                        'Oakland' => 'BayArea/Oakland',
                        'San Jose' => 'BayArea/San Jose',
                        'Sacramento' => 'BayArea/Sacramento',
                    ],
                    'Seattle' => [
                        'All locations' => 'Seattle',
                    ],
                    'Atlanta' => [
                        'All locations' => 'Atlanta',
                        'Atlanta' => 'Atlanta/Atlanta',
                        'Birmingham' => 'Atlanta/Birmingham',
                        'Chattanooga' => 'Atlanta/Chattanooga',
                        'Greenville' => 'Atlanta/Greenville',
                    ],
                    'Miami' => [
                        'All locations' => 'Miami',
                        'Miami' => 'Miami/Miami',
                        'Miami Beach' => 'Miami/Miami Beach',
                        'Fort Lauderdale' => 'Miami/Lauderdale',
                    ],
                    'Washington, DC / Maryland / Virginia' => [
                        'All locations' => 'DC',
                        'Washington, DC' => 'DC/Washington',
                        'Baltimore' => 'DC/Baltimore',
                        'Virginia' => 'DC/, VA',
                    ],
                    'Toronto' => [
                        'All locations' => 'Toronto',
                        'Toronto' => 'Toronto/Toronto',
                    ],
                    'Iowa / Nebraska' => [
                        'All locations' => 'Iowa',
                        'Iowa' => 'Iowa/, IA)',
                        'Nebraska' => 'Iowa/, NE)',
                    ],
                    'Texas' => [
                        'All locations' => 'Texas',
                        'Austin' => 'Texas/Austin',
                        'Dallas' => 'Texas/Dallas Worth Arlington',
                        'Houston' => 'Texas/Houston',
                        'San Antonio' => 'Texas/San Antonio',
                        'El Paso' => 'Texas/El Paso',
                    ],
                    'Denver' => [
                        'All locations' => 'Denver',
                        'Denver' => 'Denver/Denver',
                    ],
                    'Chicago' => [
                        'All locations' => 'CHI',
                    ],
                    'Detroit' => [
                        'All locations' => 'Detroit',
                    ],
                    'Massachusetts' => [
                        'All locations' => 'Massachusetts',
                        'Boston' => 'Massachusetts/Boston',
                        'Cambridge' => 'Massachusetts/Cambridge',
                    ],
                    'Phoenix' => [
                        'All locations' => 'Phoenix',
                        'Phoenix' => 'Phoenix/Phoenix',
                        'Tucson' => 'Phoenix/Tucson',
                    ],
                    'Portland / Oregon' => [
                        'All locations' => 'ORE',
                        'Portland' => 'ORE/Portland',
                    ],
                    'Vancouver' => [
                        'All locations' => 'BC',
                        'Vancouver' => 'BC/Vancouver',
                    ],
                ],
            ],
        ],
    ];

    public function getURI(): string
    {
        $listing = (string) ($this->getInput('listing') ?? 'LosAngeles');
        return self::URI . 'eventlisting_' . explode('/', $listing)[0] . '.php';
    }

    public function getName(): string
    {
        $listing = $this->getInput('listing');
        foreach (self::PARAMETERS['']['listing']['values'] as $region => $locations) {
            $location = array_search($listing, $locations, true);
            if ($location !== false) {
                return '19Hz - ' . $region . ($location === 'All locations' ? '' : ' - ' . $location);
            }
        }
        return self::NAME;
    }

    public function collectData(): void
    {
        $uri = $this->getURI();
        $cacheKey = self::APCU_KEY_PREFIX . $uri;
        $html = apcu_fetch($cacheKey, $success);
        if ($success === false || is_string($html) === false || $html === '') {
            $html = getContents($uri);
            apcu_store($cacheKey, $html, self::LISTING_CACHE_TTL);
        }
        $dom = parseHtmlDocument($html);

        $tables = [];
        foreach ($dom->querySelectorAll('table') as $table) {
            foreach ($table->querySelectorAll('th') as $th) {
                if ($this->collapseWhitespace($th->textContent ?? '') === 'Event Title @ Venue') {
                    $tables[] = $table;
                    break;
                }
            }
        }
        if ($tables === []) {
            throwServerException('Could not find the 19Hz event listings');
        }

        $filter = explode('/', (string) ($this->getInput('listing') ?? ''), 2)[1] ?? '';
        $seen = [];
        foreach ($tables as $table) {
            foreach ($table->querySelectorAll('tr') as $row) {
                $cells = $row->querySelectorAll('td');
                if ($cells->length < 6) {
                    continue;
                }
                $fields = [];
                foreach ($cells as $cell) {
                    foreach ($cell->querySelectorAll('br') as $br) {
                        $br->replaceWith(' ');
                    }
                    $fields[] = $this->collapseWhitespace($cell->textContent ?? '');
                }
                [$when, $title, $tags, $admission, $organizers] = $fields;
                if ($title === '' || $this->matchesLocation($filter, ...$fields) === false) {
                    continue;
                }

                $links = [];
                foreach ($row->querySelectorAll('a[href]') as $anchor) {
                    $url = urljoin($uri, trim($anchor->getAttribute('href') ?? ''));
                    if (preg_match('~^https?://~i', $url) === 1) {
                        $links[$url] = trim($anchor->textContent ?? '');
                    }
                }

                $content = '<p><strong>' . e($title) . '</strong></p><p>' . e($when) . '</p>';
                foreach (['Genres' => $tags, 'Price / age' => $admission, 'Organizers' => $organizers] as $label => $value) {
                    if ($value !== '') {
                        $content .= '<p>' . $label . ': ' . e($value) . '</p>';
                    }
                }
                foreach ($links as $url => $label) {
                    $content .= '<p><a href="' . e($url) . '">' . e($label !== '' ? $label : $url) . '</a></p>';
                }

                $day = $fields[6] ?? '';
                $day = $day !== '' ? $day : $when;
                $id = $uri . '|' . $day . '|' . $title;
                if (isset($seen[$id]) === true) {
                    continue;
                }
                $seen[$id] = true;

                $this->items[] = [
                    'uid' => $id,
                    'title' => $title,
                    'uri' => array_key_first($links) ?? $uri,
                    'content' => $content,
                    'categories' => array_values(array_filter(array_map(trim(...), explode(',', $tags)), static fn(string $tag): bool => $tag !== '')),
                ];
            }
        }
    }

    private function collapseWhitespace(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function matchesLocation(string $filter, string ...$fields): bool
    {
        if ($filter === '') {
            return true;
        }
        $alternatives = ['inland bernardino riverside', 'Tampa Petersburg', 'Dallas Worth Arlington'];
        $terms = in_array($filter, $alternatives, true) === true ? explode(' ', $filter) : [$filter];
        foreach ($terms as $term) {
            foreach ($fields as $field) {
                if (stripos($field, ltrim($term, '-')) !== false) {
                    return $term[0] !== '-';
                }
            }
        }
        return $filter[0] === '-';
    }
}
