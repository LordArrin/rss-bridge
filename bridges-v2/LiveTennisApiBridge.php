<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;

final class LiveTennisApiBridge extends BridgeAbstract
{
    public const NAME = 'Live Tennis API';
    public const URI = 'https://livetennisapi.com/';
    public const DESCRIPTION = 'Tennis scores, schedule, results and fixtures for ATP, WTA, Challenger and ITF (needs a Live Tennis API key)';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 900;

    public const CONFIGURATION = [
        'api_key' => [
            'required' => false,
        ],
    ];

    public const PARAMETERS = [
        'global' => [
            'api_key' => [
                'name' => 'API Key',
                'type' => 'text',
                'required' => false,
                'title' => 'Your Live Tennis API key. Leave empty to use server default',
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
        '' => [
            'mode' => [
                'name' => 'Feed',
                'type' => 'list',
                'title' => 'Which slate of matches to publish',
                'defaultValue' => 'live',
                'values' => [
                    'Live matches' => 'live',
                    'Today, still to start' => 'today',
                    'Today, finished (needs a paid plan)' => 'results',
                    'Upcoming fixtures' => 'fixtures',
                ],
            ],
            'tour' => [
                'name' => 'Tour',
                'type' => 'list',
                'title' => 'Each tour covers its own singles and doubles draws',
                'defaultValue' => 'all',
                'values' => [
                    'All tours' => 'all',
                    'ATP' => 'atp',
                    'WTA' => 'wta',
                    'Challenger' => 'challenger',
                    'ITF' => 'itf',
                    'Juniors' => 'juniors',
                ],
            ],
            'draw' => [
                'name' => 'Draw',
                'type' => 'list',
                'title' => 'Team ties, where one event type covers both, match neither singles nor doubles',
                'defaultValue' => 'all',
                'values' => [
                    'Singles and doubles' => 'all',
                    'Singles' => 'singles',
                    'Doubles' => 'doubles',
                ],
            ],
            'player' => [
                'name' => 'Player name contains',
                'type' => 'text',
                'required' => false,
                'title' => 'Optional. Matched against both player names in the page that was fetched, case-insensitively',
                'exampleValue' => 'Sinner',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'How many matches to ask the api for, 1 to 200',
                'defaultValue' => 10,
                'exampleValue' => 10,
            ],
        ],
    ];

    private const string API_BASE = 'https://api.livetennisapi.com/api/public/v1';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    public function collectData(): void
    {
        $apiKey = $this->resolveCredential('api_key');
        if ($apiKey === '') {
            throwClientException(sprintf(
                'This bridge needs a Live Tennis API key. Provide it in the bridge parameters or in the [LiveTennisApiBridge] section of /config/.bridges as api_key = "yourkey". Keys are issued at %s',
                self::URI
            ));
        }

        $mode = (string) $this->getInput('mode');
        if ($mode === '') {
            $mode = 'live';
        }

        $today = gmdate('Y-m-d');
        $path = $mode === 'fixtures' ? '/fixtures' : '/matches';
        $query = match ($mode) {
            'today' => ['status' => 'upcoming', 'from' => $today, 'to' => $today],
            'results' => ['status' => 'completed', 'from' => $today, 'to' => $today],
            'fixtures' => [],
            default => ['status' => 'live'],
        };

        $tour = (string) $this->getInput('tour');
        if ($tour !== '' && $tour !== 'all') {
            $query['tour'] = $tour;
        }

        $draw = (string) $this->getInput('draw');
        if ($draw !== '' && $draw !== 'all') {
            $query['draw'] = $draw;
        }

        $query['limit'] = $this->getLimit();

        $rows = $this->fetchList($path, $query, $apiKey);
        $nameFilter = trim((string) $this->getInput('player'));
        $isFixture = $mode === 'fixtures';

        foreach ($rows as $row) {
            if (is_array($row) === false) {
                continue;
            }
            if ($nameFilter !== '' && self::namesContain($row, $isFixture, $nameFilter) === false) {
                continue;
            }
            $item = $isFixture === true ? $this->fixtureToItem($row) : $this->matchToItem($row);
            if ($item === null) {
                continue;
            }
            $this->items[] = $item;
        }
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

    private function resolveCredential(string $name): string
    {
        $input = $this->getInput($name);
        if ($input !== null && $input !== '') {
            return (string) $input;
        }

        $option = $this->getOption($name);
        if ($option !== null && $option !== '') {
            return (string) $option;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function namesContain(array $row, bool $isFixture, string $needle): bool
    {
        if ($isFixture === true) {
            $names = [self::text($row['player1_name'] ?? null), self::text($row['player2_name'] ?? null)];
        } else {
            $players = isset($row['players']) === true && is_array($row['players']) === true ? $row['players'] : [];
            $names = [self::playerName($players['p1'] ?? null), self::playerName($players['p2'] ?? null)];
        }

        return array_any($names, static fn(string $name): bool => $name !== '' && stripos($name, $needle) !== false);
    }

    private function getLimit(): int
    {
        $limit = (int) ($this->getInput('limit') ?? 10);

        return clamp($limit, 1, 200);
    }

    /**
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    private function fetchList(string $path, array $query, string $apiKey): array
    {
        $url = self::API_BASE . $path . '?' . http_build_query($query);
        $headers = [
            'Accept: application/json',
            'X-API-Key: ' . $apiKey,
        ];

        try {
            $body = $this->fetchContents($url, $headers);
        } catch (\HttpException $e) {
            if ($e->response === null) {
                throw $e;
            }
            throw $this->apiException($e);
        }

        try {
            $json = Json::decode($body);
        } catch (\JsonException) {
            throwServerException('The Live Tennis API returned a body that is not valid JSON');
        }

        if (is_array($json) === false || isset($json['data']) === false || is_array($json['data']) === false) {
            throwServerException('The Live Tennis API response carried no data array');
        }

        return array_values($json['data']);
    }

    private function apiException(\HttpException $e): \HttpException
    {
        $code = $e->getCode();
        $error = '';
        $detail = '';
        if ($e->response !== null) {
            try {
                $decoded = Json::decode($e->response->getBody());
                if (is_array($decoded) === true) {
                    $error = isset($decoded['error']) === true && is_string($decoded['error']) === true ? $decoded['error'] : '';
                    $detail = isset($decoded['detail']) === true && is_string($decoded['detail']) === true ? $decoded['detail'] : '';
                }
            } catch (\JsonException $jsonException) {
                $this->logger?->info('livetennisapi: error response body was not valid JSON: ' . $jsonException->getMessage());
            }
        }

        $suffix = '';
        if ($detail !== '') {
            $suffix = ' The api said: ' . $detail;
        } elseif ($error !== '') {
            $suffix = ' The api said: ' . $error;
        }

        $retryAfter = $e->retryAfter;
        $retrySuffix = $retryAfter !== null ? ' Retry after ' . $retryAfter . ' seconds.' : '';

        return match ($code) {
            400 => new \ClientException('The Live Tennis API rejected the query (400).' . $suffix, 400, $e->response),
            401 => new \ClientException('The Live Tennis API rejected the configured api_key (401). Check your API key.' . $suffix, 401, $e->response),
            403 => new \ClientException('This feed is not included in the plan the configured api_key holds (403).' . $suffix, 403, $e->response),
            429 => new \RateLimitException('Rate limited by the Live Tennis API (429).' . $retrySuffix . $suffix, $retryAfter ?? 3600, $e->response),
            default => $code === 0 ? $e : new \HttpException(sprintf('The Live Tennis API request failed with status %d.%s', $code, $suffix), $code, $e->response),
        };
    }

    /**
     * @param array<string, mixed> $match
     * @return array<string, mixed>|null
     */
    private function matchToItem(array $match): ?array
    {
        $id = $match['id'] ?? null;
        if (is_numeric($id) === false) {
            return null;
        }
        $id = (int) $id;

        $players = isset($match['players']) === true && is_array($match['players']) === true ? $match['players'] : [];
        $p1 = self::playerName($players['p1'] ?? null, 'Player 1');
        $p2 = self::playerName($players['p2'] ?? null, 'Player 2');

        $score = isset($match['score']) === true && is_array($match['score']) === true ? $match['score'] : null;
        $gamesText = self::formatGamesBySet($score === null ? null : ($score['games'] ?? null));
        $status = self::statusLabel($match, $p1, $p2);
        $tournament = self::text($match['tournament'] ?? null);

        $title = $p1 . ' v ' . $p2;
        if ($gamesText !== '') {
            $title .= ' ' . $gamesText;
        }
        $title .= ' (' . $status . ')';
        if ($tournament !== '') {
            $title .= ' — ' . $tournament;
        }

        $item = [
            'title' => $title,
            'uri' => self::API_BASE . '/matches/' . $id,
            'uid' => 'livetennisapi:match:' . $id,
            'author' => $tournament !== '' ? $tournament : 'Live Tennis API',
            'categories' => self::categories($match),
            'content' => self::matchContent($match, $score, $p1, $p2, $status, $gamesText),
        ];

        $timestamp = self::matchTimestamp($match, $score);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $fixture
     * @return array<string, mixed>|null
     */
    private function fixtureToItem(array $fixture): ?array
    {
        $id = $fixture['id'] ?? null;
        if (is_numeric($id) === false) {
            return null;
        }
        $id = (int) $id;

        $p1 = self::text($fixture['player1_name'] ?? null, 'Player 1');
        $p2 = self::text($fixture['player2_name'] ?? null, 'Player 2');
        $tournament = self::text($fixture['tournament'] ?? null);
        $startTime = self::text($fixture['start_time'] ?? null);
        $eventDate = self::text($fixture['event_date'] ?? null);

        if ($startTime !== '') {
            $when = 'starts ' . self::formatInstant($startTime);
        } elseif ($eventDate !== '') {
            $when = 'scheduled for ' . $eventDate . ', no time yet';
        } else {
            $when = 'no start time published';
        }

        $title = $p1 . ' v ' . $p2 . ' (' . $when . ')';
        if ($tournament !== '') {
            $title .= ' — ' . $tournament;
        }

        $rows = [];
        if ($tournament !== '') {
            $rows['Tournament'] = $tournament . self::suffix(self::text($fixture['round'] ?? null), ' — ');
        }
        $rows['When'] = ucfirst($when);
        if (self::text($fixture['surface'] ?? null) !== '') {
            $rows['Surface'] = self::text($fixture['surface'] ?? null);
        }
        if (self::text($fixture['tour'] ?? null) !== '') {
            $rows['Tour'] = self::text($fixture['tour'] ?? null);
        }
        if (self::text($fixture['status'] ?? null) !== '') {
            $rows['Status'] = self::text($fixture['status'] ?? null);
        }
        $rows['Players'] = $p1 . ' v ' . $p2;

        $item = [
            'title' => $title,
            'uri' => self::API_BASE . '/matches/' . $id,
            'uid' => 'livetennisapi:fixture:' . $id,
            'author' => $tournament !== '' ? $tournament : 'Live Tennis API',
            'content' => self::renderRows($rows),
        ];

        $timestamp = self::parseInstant($startTime);
        $timestamp ??= self::parseInstant($eventDate);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $match
     * @param array<string, mixed>|null $score
     */
    private static function matchContent(array $match, ?array $score, string $p1, string $p2, string $status, string $gamesText): string
    {
        $rows = [];

        $tournament = self::text($match['tournament'] ?? null);
        if ($tournament !== '') {
            $rows['Tournament'] = $tournament . self::suffix(self::text($match['round'] ?? null), ' — ');
        }
        $surface = self::text($match['surface'] ?? null);
        if ($surface !== '') {
            $indoor = isset($match['indoor']) === true && (bool) $match['indoor'];
            $rows['Surface'] = $surface . ($indoor === true ? ' (indoor)' : '');
        }
        $draw = self::text($match['draw'] ?? null);
        if ($draw !== '') {
            $rows['Draw'] = $draw;
        }
        $format = self::text($match['format'] ?? null);
        if ($format === 'BO5') {
            $rows['Format'] = 'best of five';
        } elseif ($format === 'BO3') {
            $rows['Format'] = 'best of three';
        }

        $rows['Status'] = $status;

        if ($score !== null) {
            $sets = $score['sets'] ?? null;
            if (is_array($sets) === true && isset($sets[0]) === true && isset($sets[1]) === true && is_numeric($sets[0]) === true && is_numeric($sets[1]) === true) {
                $rows['Sets'] = (int) $sets[0] . '-' . (int) $sets[1];
            }
            if ($gamesText !== '') {
                $rows['Games by set'] = $gamesText;
            }

            $points = self::formatPoints($score);
            if ($points !== '') {
                $isTiebreak = isset($score['is_tiebreak']) === true && (bool) $score['is_tiebreak'];
                $rows[$isTiebreak === true ? 'Tiebreak' : 'Current game'] = $points;
            }

            $server = self::serverNumber($score);
            if ($server !== null) {
                $rows['Serving'] = $server === 1 ? $p1 : $p2;
            }
            $isBreak = self::isBreakPoint($score);
            if ($isBreak === true) {
                $rows['Break point'] = ($server === 1 ? $p2 : $p1) . ' is a point from the break';
            }

            $stamp = self::text($score['timestamp'] ?? null);
            if ($stamp !== '') {
                $rows['Score read at'] = self::formatInstant($stamp);
            }
        }

        $scheduled = self::text($match['scheduled_time'] ?? null);
        if ($scheduled !== '') {
            $rows['Scheduled'] = self::formatInstant($scheduled);
        }
        $liveAt = self::text($match['live_at'] ?? null);
        if ($liveAt !== '') {
            $rows['Last seen in play'] = self::formatInstant($liveAt);
        }

        $players = isset($match['players']) === true && is_array($match['players']) === true ? $match['players'] : [];
        $rows['Players'] = self::playerLine($players['p1'] ?? null, $p1) . ' v ' . self::playerLine($players['p2'] ?? null, $p2);

        return self::renderRows($rows);
    }

    /**
     * @param array<string, mixed>|null $score
     */
    private static function isBreakPoint(?array $score): bool
    {
        if ($score === null) {
            return false;
        }
        $isTiebreak = isset($score['is_tiebreak']) === true && (bool) $score['is_tiebreak'];
        if ($isTiebreak === true) {
            return false;
        }
        $server = self::serverNumber($score);
        if ($server === null) {
            return false;
        }
        $points = $score['points'] ?? null;
        if (is_array($points) === false) {
            return false;
        }
        $serverPoints = $points[$server - 1] ?? null;
        $receiverPoints = $points[$server === 1 ? 1 : 0] ?? null;
        if (is_string($serverPoints) === false || is_string($receiverPoints) === false) {
            return false;
        }
        if ($receiverPoints === 'AD') {
            return true;
        }
        if ($receiverPoints !== '40') {
            return false;
        }
        $validServerPoints = ['0', '15', '30'];

        return in_array($serverPoints, $validServerPoints, true) === true;
    }

    /**
     * @param array<string, mixed>|null $score
     */
    private static function serverNumber(?array $score): ?int
    {
        if ($score === null) {
            return null;
        }
        $server = $score['server'] ?? null;
        if (is_numeric($server) === false) {
            return null;
        }
        $server = (int) $server;

        return ($server === 1 || $server === 2) ? $server : null;
    }

    private static function formatGamesBySet(mixed $games): string
    {
        if (is_array($games) === false || is_array($games[0] ?? null) === false || is_array($games[1] ?? null) === false) {
            return '';
        }
        $first = array_values($games[0]);
        $second = array_values($games[1]);
        $sets = [];
        $setCount = max(count($first), count($second));
        for ($i = 0; $i < $setCount; $i++) {
            $a = $first[$i] ?? null;
            $b = $second[$i] ?? null;
            if (is_numeric($a) === false || is_numeric($b) === false) {
                continue;
            }
            $sets[] = (int) $a . '-' . (int) $b;
        }

        return implode(' ', $sets);
    }

    /**
     * @param array<string, mixed> $score
     */
    private static function formatPoints(array $score): string
    {
        $points = $score['points'] ?? null;
        if (is_array($points) === false) {
            return '';
        }
        $a = $points[0] ?? null;
        $b = $points[1] ?? null;
        if (is_string($a) === false || is_string($b) === false || $a === '' || $b === '') {
            return '';
        }

        return $a . '-' . $b;
    }

    /**
     * @param array<string, mixed> $match
     */
    private static function statusLabel(array $match, string $p1, string $p2): string
    {
        $status = self::text($match['status'] ?? null);
        if ($status !== 'completed') {
            $eventStatus = self::text($match['event_status'] ?? null);
            if ($status === 'live' && $eventStatus === 'Interrupted') {
                return 'live, interrupted';
            }
            if ($status === 'cancelled') {
                return $eventStatus !== '' ? 'cancelled, ' . strtolower($eventStatus) : 'cancelled';
            }

            return $status !== '' ? $status : 'unknown';
        }

        $winner = $match['winner'] ?? null;
        $winnerName = '';
        if (is_numeric($winner) === true) {
            $winnerName = ((int) $winner) === 1 ? $p1 : $p2;
        }
        $withdrew = $match['withdrew'] ?? null;
        $withdrewName = '';
        if (is_numeric($withdrew) === true) {
            $withdrewName = ((int) $withdrew) === 1 ? $p1 : $p2;
        }

        $outcome = self::text($match['outcome'] ?? null);

        return match ($outcome) {
            'retired' => $withdrewName !== '' ? $withdrewName . ' retired' : 'retired',
            'walkover' => $winnerName !== '' ? 'walkover to ' . $winnerName : 'walkover',
            'default' => $winnerName !== '' ? 'default, ' . $winnerName . ' through' : 'default',
            'abandoned' => 'abandoned unfinished',
            'unresolved' => 'closed unfinished, result unresolved',
            default => $winnerName !== '' ? $winnerName . ' won' : 'completed',
        };
    }

    /**
     * @param array<string, mixed> $match
     * @param array<string, mixed>|null $score
     */
    private static function matchTimestamp(array $match, ?array $score): ?int
    {
        $candidates = [];
        if ($score !== null) {
            $candidates[] = self::text($score['timestamp'] ?? null);
        }
        $candidates[] = self::text($match['live_at'] ?? null);
        $candidates[] = self::text($match['scheduled_time'] ?? null);

        foreach ($candidates as $candidate) {
            $timestamp = self::parseInstant($candidate);
            if ($timestamp !== null) {
                return $timestamp;
            }
        }

        return null;
    }

    private static function parseInstant(string $instant): ?int
    {
        if ($instant === '') {
            return null;
        }
        $parsed = strtotime($instant);

        return $parsed !== false ? $parsed : null;
    }

    /**
     * @param array<string, mixed> $match
     * @return list<string>
     */
    private static function categories(array $match): array
    {
        $categories = [];
        foreach (['tour', 'draw', 'round_code'] as $field) {
            $value = self::text($match[$field] ?? null);
            if ($value !== '') {
                $categories[] = $value;
            }
        }

        return $categories;
    }

    private static function playerName(mixed $player, string $fallback = ''): string
    {
        if (is_array($player) === false) {
            return $fallback;
        }

        return self::text($player['name'] ?? null, $fallback);
    }

    private static function playerLine(mixed $player, string $name): string
    {
        if (is_array($player) === false) {
            return $name;
        }
        $notes = [];
        $country = self::text($player['country'] ?? null);
        if ($country !== '') {
            $notes[] = strtoupper($country);
        }
        $ranking = $player['ranking'] ?? null;
        if (is_numeric($ranking) === true) {
            $notes[] = 'no. ' . (int) $ranking;
        }

        return $notes === [] ? $name : $name . ' (' . implode(', ', $notes) . ')';
    }

    private static function formatInstant(string $instant): string
    {
        $timestamp = strtotime($instant);
        if ($timestamp === false) {
            return $instant;
        }

        return gmdate('Y-m-d H:i', $timestamp) . ' UTC';
    }

    /**
     * @param array<string, string> $rows
     */
    private static function renderRows(array $rows): string
    {
        $html = '';
        foreach ($rows as $label => $value) {
            if ($value === '') {
                continue;
            }
            $html .= sprintf('<li><strong>%s:</strong> %s</li>', e($label), e($value));
        }

        return '<ul>' . $html . '</ul>';
    }

    private static function suffix(string $value, string $separator): string
    {
        return $value === '' ? '' : $separator . $value;
    }

    private static function text(mixed $value, string $fallback = ''): string
    {
        if (is_string($value) === true && trim($value) !== '') {
            return trim($value);
        }
        if (is_int($value) === true || is_float($value) === true) {
            return (string) $value;
        }

        return $fallback;
    }
}
