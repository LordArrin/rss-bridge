<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;

final class TheJobsApiBridge extends BridgeAbstract
{
    public const NAME = 'The Jobs API';
    public const URI = 'https://thejobsapi.com/';
    public const DESCRIPTION = 'Up to 100 matches from the free daily feed of 500 US jobs.';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        '' => [
            'title' => [
                'name' => 'Job title',
                'exampleValue' => 'engineer',
            ],
            'city' => [
                'name' => 'City',
            ],
            'remote' => [
                'name' => 'Remote only',
                'type' => 'checkbox',
            ],
        ],
    ];

    public function getName(): string
    {
        $title = trim((string) $this->getInput('title'));
        return $title !== '' ? 'TheJobsApi - ' . $title : parent::getName();
    }

    public function collectData(): void
    {
        $params = ['limit' => 100];
        foreach (['title', 'city'] as $key) {
            $value = trim((string) $this->getInput($key));
            if ($value !== '') {
                $params[$key] = $value;
            }
        }
        if ((bool) $this->getInput('remote') === true) {
            $params['remote'] = 'true';
        }

        $url = 'https://api.thejobsapi.com/v1/demo/jobs?' . http_build_query($params);
        $data = Json::decode(getContents($url));

        if (is_array($data) === false || isset($data['jobs']) === false || is_array($data['jobs']) === false) {
            throwServerException('Missing jobs in The Jobs API response');
        }

        foreach ($data['jobs'] as $job) {
            if (is_array($job) === false) {
                continue;
            }

            $title = isset($job['title']) === true && is_string($job['title']) === true ? trim($job['title']) : '';
            $uri = isset($job['url']) === true && is_string($job['url']) === true ? $job['url'] : '';
            if ($title === '' || $uri === '') {
                continue;
            }

            $scheme = parse_url($uri, PHP_URL_SCHEME);
            if (in_array($scheme, ['https', 'http'], true) === false) {
                continue;
            }

            $locations = [];
            $rawLocations = $job['locations'] ?? [];
            if (is_array($rawLocations) === true) {
                foreach ($rawLocations as $location) {
                    if (is_array($location) === false) {
                        continue;
                    }
                    $label = isset($location['label']) === true && is_string($location['label']) === true ? trim($location['label']) : '';
                    if ($label !== '') {
                        $locations[] = $label;
                    }
                }
            }

            $description = isset($job['description_text']) === true && is_string($job['description_text']) === true ? $job['description_text'] : '';

            $item = [
                'uri' => $uri,
                'title' => $title . ($locations !== [] ? ' (' . implode(', ', $locations) . ')' : ''),
                'author' => isset($job['organization']) === true && is_string($job['organization']) === true ? $job['organization'] : null,
                'content' => nl2br(e($description)),
            ];

            if (isset($job['posted_at']) === true && is_string($job['posted_at']) === true) {
                $timestamp = strtotime($job['posted_at']);
                if ($timestamp !== false) {
                    $item['timestamp'] = $timestamp;
                }
            }

            $this->items[] = $item;
        }
    }
}
