<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function urljoin;

final class SamsungMobileChangelogBridge extends BridgeAbstract
{
    public const NAME = 'Samsung Mobile Changelog';
    public const URI = 'https://doc.samsungmobile.com/';
    public const DESCRIPTION = 'Changelog of selected device from the Samsung Mobile documentation in English';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 86400;

    public const string STR_BUILD_NUMBER = 'Build Number';
    public const string STR_ANDROID_VERSION = 'Android version';
    public const string STR_RELEASE_DATE = 'Release Date';
    public const string STR_SECURITY_PATCH_LEVEL = 'Security patch level';

    public const PARAMETERS = [
        [
            'device' => [
                'name' => 'Device Model',
                'title' => 'The model name found in Settings → About phone/tablet\nSM-931B/DS → SM-S931B',
                'required' => true,
                'exampleValue' => 'SM-S931B',
            ],
            'region' => [
                'name' => 'Region',
                'title' => 'The 3 letter region code found in Service provider software version in\nSettings → About phone/tablet → Software information',
                'required' => true,
                'exampleValue' => 'EUX',
            ],
        ]
    ];

    private string $deviceName = '';

    public function collectData(): void
    {
        $url = $this->getURI();
        $html = getContents($url);
        if ($html === '') {
            throwServerException('Could not request changelog page: ' . $url);
        }

        $dom = parseHtmlDocument($html);

        $dfltPageInput = $dom->querySelector('input#dflt_page');
        if ($dfltPageInput !== null) {
            $dfltPageValue = $dfltPageInput->getAttribute('value') ?? '';
            if ($dfltPageValue === '') {
                throwServerException('Unable to find English version (empty dflt_page value)');
            }
            $urlLanguage = urljoin($url, $dfltPageValue);
        } else {
            $enOptionValue = $dom->querySelector('option[value*="eng.html"]')?->getAttribute('value') ?? '';
            if ($enOptionValue === '') {
                throwServerException('Unable to find English version');
            }
            $urlLanguage = urljoin($url, $enOptionValue);
        }

        $html = getContents($urlLanguage);
        if ($html === '') {
            throwServerException('Could not request changelog: ' . $urlLanguage);
        }

        $dom = parseHtmlDocument($html);

        $container = $dom->querySelector('div.container');
        if ($container === null) {
            throwServerException('Unable to find container element');
        }

        $this->deviceName = trim($dom->querySelector('h1')->textContent ?? '');

        $this->parseChangelog($container, $url);
    }

    private function parseChangelog(\Dom\Element $container, string $baseUrl): void
    {
        $reachedStart = false;
        $item = [];

        foreach ($container->children as $element) {
            $tagName = $element->localName;

            if ($tagName === 'hr') {
                $reachedStart = true;
                $item = [];
                continue;
            }

            if ($reachedStart === false) {
                continue;
            }

            if ($tagName === 'div' && $element->getAttribute('class') === 'row') {
                $divs = $element->querySelectorAll('div');
                if ($divs->length >= 4) {
                    $build = str_replace(self::STR_BUILD_NUMBER . ' : ', '', trim($divs->item(0)->textContent ?? ''));
                    $version = str_replace(self::STR_ANDROID_VERSION . ' : ', '', trim($divs->item(1)->textContent ?? ''));
                    $date = str_replace(self::STR_RELEASE_DATE . ' : ', '', trim($divs->item(2)->textContent ?? ''));
                    $patch = str_replace(self::STR_SECURITY_PATCH_LEVEL . ' : ', '', trim($divs->item(3)->textContent ?? ''));

                    $item['title'] = $date . ' ' . $build;
                    $item['uri'] = $baseUrl;
                    $item['uid'] = $build . '|' . $date;

                    $timestamp = strtotime($date);
                    if ($timestamp !== false) {
                        $item['timestamp'] = $timestamp;
                    }

                    $content = '';
                    $content .= '<b>' . e(self::STR_BUILD_NUMBER) . ':</b> ' . e($build) . '<br>';
                    $content .= '<b>' . e(self::STR_ANDROID_VERSION) . ':</b> ' . e($version) . '<br>';
                    $content .= '<b>' . e(self::STR_RELEASE_DATE) . ':</b> ' . e($date) . '<br>';
                    $content .= '<b>' . e(self::STR_SECURITY_PATCH_LEVEL) . ':</b> ' . e($patch) . '<br>';
                    $content .= '<br><b>Changelog: </b><br>';

                    $item['content'] = $content;
                }
                continue;
            }

            if (isset($item['content']) === true) {
                $item['content'] .= $element->innerHTML;
                $this->items[] = $item;
                $item = [];
            }
        }
    }

    private function getBaseURL(): string
    {
        $device = (string) $this->getInput('device');
        $region = (string) $this->getInput('region');

        return self::URI . $device . '/' . $region . '/';
    }

    public function getURI(): string
    {
        $device = (string) $this->getInput('device');

        return $device !== '' ? $this->getBaseURL() . 'doc.html' : self::URI;
    }

    public function getName(): string
    {
        return $this->deviceName !== '' ? $this->deviceName . ' - Changelog' : self::NAME;
    }
}
