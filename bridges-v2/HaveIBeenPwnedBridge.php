<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

final class HaveIBeenPwnedBridge extends BridgeAbstract
{
    public const NAME = 'Have I Been Pwned (HIBP)';
    public const URI = 'https://haveibeenpwned.com';
    public const string API_URI = 'https://haveibeenpwned.com/api/v3';
    public const DESCRIPTION = 'Returns list of Pwned websites';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        [
            'order' => [
                'name' => 'Order by',
                'type' => 'list',
                'values' => [
                    'Breach date' => 'breachDate',
                    'Date added to HIBP' => 'dateAdded',
                ],
                'defaultValue' => 'dateAdded',
            ],
            'item_limit' => [
                'name' => 'Limit number of returned items',
                'type' => 'number',
                'required' => true,
                'defaultValue' => 20,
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
        ],
    ];

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    private const array BREACH_TYPES = [
        'IsVerified' => [
            0 => 'Unverified breach, may be sourced from elsewhere',
        ],
        'IsFabricated' => [
            1 => 'Fabricated breach, likely not legitimate',
        ],
        'IsSensitive' => [
            1 => 'Sensitive breach, not publicly searchable',
        ],
        'IsRetired' => [
            1 => 'Retired breach, removed from system',
        ],
        'IsSpamList' => [
            1 => 'Spam list, used for spam marketing',
        ],
        'IsMalware' => [
            1 => 'Malware breach',
        ],
    ];

    /**
     * @var list<array{title: string, dateAdded: string, breachDate: string, uri: string, content: string, uid: string}>
     */
    private array $breaches = [];

    public function collectData(): void
    {
        $json = $this->fetchContents(self::API_URI . '/breaches');
        $data = json_decode($json, true);

        if (is_array($data) === false) {
            throwServerException('Invalid API response format');
        }

        foreach ($data as $breach) {
            if (is_array($breach) === false) {
                continue;
            }

            $item = [];

            $pwnCount = number_format((float) ($breach['PwnCount'] ?? 0));
            $title = (string) ($breach['Title'] ?? 'Unknown');

            $item['title'] = $title . ' - ' . $pwnCount . ' breached accounts';

            $addedDateRaw = (string) ($breach['AddedDate'] ?? '');
            $breachDateRaw = (string) ($breach['BreachDate'] ?? '');

            $item['dateAdded'] = $addedDateRaw;
            $item['breachDate'] = $breachDateRaw;
            $item['uri'] = self::URI . '/breach/' . ($breach['Name'] ?? '');

            $description = (string) ($breach['Description'] ?? '');
            $item['content'] = '<p>' . $description . '</p>';
            $item['content'] .= '<p>' . $this->breachType($breach) . '</p>';

            $breachTimestamp = strtotime($breachDateRaw);
            if ($breachTimestamp === false) {
                $breachTimestamp = time();
            }
            $breachDate = date('j F Y', $breachTimestamp);

            $addedTimestamp = strtotime($addedDateRaw);
            if ($addedTimestamp === false) {
                $addedTimestamp = time();
            }
            $addedDate = date('j F Y', $addedTimestamp);

            $dataClasses = $breach['DataClasses'] ?? [];
            if (is_array($dataClasses) === false) {
                $dataClasses = [];
            }
            $compData = implode(', ', $dataClasses);

            $item['content'] .= <<<EOD
<p>
<strong>Breach date:</strong> {$breachDate}<br>
<strong>Date added to HIBP:</strong> {$addedDate}<br>
<strong>Compromised accounts:</strong> {$pwnCount}<br>
<strong>Compromised data:</strong> {$compData}<br>
</p>
EOD;
            $item['uid'] = (string) ($breach['Name'] ?? '');
            $this->breaches[] = $item;
        }

        $this->orderBreaches();
        $this->createItems();
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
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
     * @param array<string, mixed> $breach
     */
    private function breachType(array $breach): string
    {
        $content = '';

        foreach (self::BREACH_TYPES as $type => $message) {
            $breachValue = $breach[$type] ?? null;
            if (is_bool($breachValue) === false) {
                continue;
            }

            $key = (int) $breachValue;
            if (isset($message[$key]) === true) {
                $content .= $message[$key] . '.<br>';
            }
        }

        return $content;
    }

    private function orderBreaches(): void
    {
        $sortBy = (string) ($this->getInput('order') ?? 'dateAdded');
        $sort = [];

        foreach ($this->breaches as $key => $item) {
            $sort[$key] = $item[$sortBy] ?? '';
        }

        array_multisort($sort, SORT_DESC, $this->breaches);
    }

    private function createItems(): void
    {
        $limit = (int) ($this->getInput('item_limit') ?? 20);

        if ($limit < 1) {
            $limit = 20;
        }

        foreach ($this->breaches as $breach) {
            $item = [];

            $item['title'] = (string) ($breach['title'] ?? '');
            $sortBy = (string) ($this->getInput('order') ?? 'dateAdded');
            $item['timestamp'] = (string) ($breach[$sortBy] ?? '');
            $item['uri'] = (string) ($breach['uri'] ?? '');
            $item['content'] = (string) ($breach['content'] ?? '');
            $item['uid'] = (string) ($breach['uid'] ?? '');

            $this->items[] = $item;

            if (count($this->items) >= $limit) {
                break;
            }
        }
    }
}
