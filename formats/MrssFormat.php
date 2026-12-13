<?php

declare(strict_types=1);

namespace RSSBridge\Formats;

use RSSBridge\Utils\Url;

/**
 * MrssFormat - RSS 2.0 + Media RSS
 * http://www.rssboard.org/rss-specification
 * http://www.rssboard.org/media-rss
 *
 * Validators:
 * https://validator.w3.org/feed/
 * http://www.rssboard.org/rss-validator/
 */
final class MrssFormat extends FormatAbstract
{
    public const MIME_TYPE = 'application/rss+xml';

    protected const string ATOM_NS = 'http://www.w3.org/2005/Atom';
    protected const string MRSS_NS = 'http://search.yahoo.com/mrss/';
    protected const string ITUNES_NS = 'http://www.itunes.com/dtds/podcast-1.0.dtd';

    public function getMimeType(): string
    {
        return self::MIME_TYPE;
    }

    public function render(): string
    {
        $document = \Dom\XMLDocument::createEmpty('1.0', 'UTF-8');
        $document->formatOutput = true;

        $feed = $document->createElement('rss');
        $document->appendChild($feed);
        $feed->setAttribute('version', '2.0');
        $feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:atom', self::ATOM_NS);
        $feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:media', self::MRSS_NS);

        $channel = $document->createElement('channel');
        $feed->appendChild($channel);

        $feedArray = $this->getFeed();
        $uri = self::stringify($feedArray['uri'] ?? '');
        $title = self::stringify($feedArray['name'] ?? '');

        foreach ($feedArray as $feedKey => $feedValue) {
            if ($feedKey === 'name') {
                $channelTitle = $document->createElement('title');
                $channel->appendChild($channelTitle);
                $channelTitle->appendChild($document->createTextNode($title));

                $description = $document->createElement('description');
                $channel->appendChild($description);
                $description->appendChild($document->createTextNode($title));
            } elseif ($feedKey === 'uri') {
                $link = $document->createElement('link');
                $channel->appendChild($link);
                $link->appendChild($document->createTextNode($uri));

                $linkAlternate = $document->createElementNS(self::ATOM_NS, 'link');
                $channel->appendChild($linkAlternate);
                $linkAlternate->setAttribute('rel', 'alternate');
                $linkAlternate->setAttribute('type', 'text/html');
                $linkAlternate->setAttribute('href', $uri);

                $linkSelf = $document->createElementNS(self::ATOM_NS, 'link');
                $channel->appendChild($linkSelf);
                $linkSelf->setAttribute('rel', 'self');
                $linkSelf->setAttribute('type', 'application/atom+xml');
                $feedUrl = Url::getCanonicalUrl();
                $linkSelf->setAttribute('href', $feedUrl);
            } elseif ($feedKey === 'icon') {
                $icon = $feedValue;
                if ((bool) $icon === true) {
                    $feedImage = $document->createElement('image');
                    $channel->appendChild($feedImage);
                    $iconUrl = $document->createElement('url');
                    $iconUrl->appendChild($document->createTextNode(self::stringify($icon)));
                    $feedImage->appendChild($iconUrl);
                    $iconTitle = $document->createElement('title');
                    $iconTitle->appendChild($document->createTextNode($title));
                    $feedImage->appendChild($iconTitle);
                    $iconLink = $document->createElement('link');
                    $iconLink->appendChild($document->createTextNode($uri));
                    $feedImage->appendChild($iconLink);
                }
            } elseif ($feedKey === 'itunes') {
                $feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:itunes', self::ITUNES_NS);
                $itunesItems = is_array($feedValue) === true ? $feedValue : [];
                foreach ($itunesItems as $itunesKey => $itunesValue) {
                    $itunesProperty = $document->createElementNS(self::ITUNES_NS, self::stringify($itunesKey));
                    $channel->appendChild($itunesProperty);
                    $itunesProperty->appendChild($document->createTextNode(self::stringify($itunesValue)));
                }
            } else {
                $element = $document->createElement($feedKey);
                $channel->appendChild($element);
                $element->appendChild($document->createTextNode(self::stringify($feedValue)));
            }
        }

        foreach ($this->getItems() as $item) {
            $itemArray = $item->toArray();
            $itemTimestamp = $item->getTimestamp();
            $itemTitle = $item->getTitle();
            $itemUri = $item->getURI();
            $itemContent = $item->getContent() ?? '';
            $itemUid = $item->getUid();
            $isPermaLink = 'false';

            if (($itemUid === null || $itemUid === '') && $itemUri !== null && $itemUri !== '') {
                $itemUid = $itemUri;
                $isPermaLink = 'true';
            }

            if ($itemUid === null || $itemUid === '') {
                $itemUid = hash('sha1', ($itemTitle ?? '') . $itemContent);
            }

            $entry = $document->createElement('item');
            $channel->appendChild($entry);

            if ($itemTitle !== null && $itemTitle !== '') {
                $entryTitle = $document->createElement('title');
                $entry->appendChild($entryTitle);
                $entryTitle->appendChild($document->createTextNode($itemTitle));
            }

            if (isset($itemArray['itunes']) === true) {
                $feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:itunes', self::ITUNES_NS);
                $itunesItems = is_array($itemArray['itunes']) === true ? $itemArray['itunes'] : [];
                foreach ($itunesItems as $itunesKey => $itunesValue) {
                    $itunesProperty = $document->createElementNS(self::ITUNES_NS, self::stringify($itunesKey));
                    $entry->appendChild($itunesProperty);
                    $itunesProperty->appendChild($document->createTextNode(self::stringify($itunesValue)));
                }

                $enclosure = $itemArray['enclosure'] ?? null;
                if (is_array($enclosure) === true) {
                    $enclosureUrl = self::stringify($enclosure['url'] ?? '');
                    if ($enclosureUrl !== '') {
                        $itunesEnclosure = $document->createElement('enclosure');
                        $entry->appendChild($itunesEnclosure);
                        $itunesEnclosure->setAttribute('url', $enclosureUrl);
                        $itunesEnclosure->setAttribute('length', self::stringify($enclosure['length'] ?? ''));
                        $itunesEnclosure->setAttribute('type', self::stringify($enclosure['type'] ?? ''));
                    }
                }
            }

            if ($itemUri !== null && $itemUri !== '') {
                $entryLink = $document->createElement('link');
                $entry->appendChild($entryLink);
                $entryLink->appendChild($document->createTextNode($itemUri));
            }

            $entryGuid = $document->createElement('guid');
            $entryGuid->setAttribute('isPermaLink', $isPermaLink);
            $entry->appendChild($entryGuid);
            $entryGuid->appendChild($document->createTextNode($itemUid));

            if ($itemTimestamp !== null) {
                $entryPublished = $document->createElement('pubDate');
                $entry->appendChild($entryPublished);
                $entryPublished->appendChild($document->createTextNode(gmdate(\DATE_RFC2822, $itemTimestamp)));
            }

            if ($itemContent !== '') {
                $entryDescription = $document->createElement('description');
                $entry->appendChild($entryDescription);
                $entryDescription->appendChild($document->createTextNode($itemContent));
            }

            foreach ($item->getEnclosures() as $enclosure) {
                $entryEnclosure = $document->createElementNS(self::MRSS_NS, 'content');
                $entry->appendChild($entryEnclosure);
                $entryEnclosure->setAttribute('url', $enclosure);
                $entryEnclosure->setAttribute('type', Url::parseMimeType($enclosure));
            }

            foreach ($item->getCategories() as $category) {
                $entryCategory = $document->createElement('category');
                $entry->appendChild($entryCategory);
                $entryCategory->appendChild($document->createTextNode($category));
            }
        }

        $xml = $document->saveXml();
        if ($xml === false) {
            throw new \Exception('Failed to render MRSS XML feed');
        }
        return $xml;
    }

    private static function stringify(mixed $value): string
    {
        return is_scalar($value) === true ? (string) $value : '';
    }
}
