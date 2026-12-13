<?php

declare(strict_types=1);

namespace RSSBridge\Formats;

use RSSBridge\Utils\Url;

/**
 * AtomFormat - RFC 4287: The Atom Syndication Format
 * https://tools.ietf.org/html/rfc4287
 *
 * Validator: https://validator.w3.org/feed/
 *
 * Rendering is deterministic for a given (feed, items, lastModified) triple:
 * no wall-clock value is read once DisplayAction has supplied a lastModified
 * anchor, so the rendered body - and therefore the ETag derived from it - stays
 * byte-identical across repeated renders of the same cached payload.
 */
final class AtomFormat extends FormatAbstract
{
    public const MIME_TYPE = 'application/atom+xml';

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

        $feedUrl = Url::getCanonicalUrl();

        $feedUpdated = $this->getLastModified();
        if ($feedUpdated === 0) {
            $feedUpdated = time();
        }

        $feed = $document->createElementNS(self::ATOM_NS, 'feed');
        $document->appendChild($feed);
        $feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:media', self::MRSS_NS);

        $feedArray = $this->getFeed();
        foreach ($feedArray as $feedKey => $feedValue) {
            if ($feedKey === 'name') {
                $title = $document->createElementNS(self::ATOM_NS, 'title');
                $feed->appendChild($title);
                $title->setAttribute('type', 'text');
                $title->appendChild($document->createTextNode(self::stringify($feedValue)));
            } elseif ($feedKey === 'icon') {
                if ((bool) $feedValue === true) {
                    $icon = $document->createElementNS(self::ATOM_NS, 'icon');
                    $feed->appendChild($icon);
                    $icon->appendChild($document->createTextNode(self::stringify($feedValue)));

                    $logo = $document->createElementNS(self::ATOM_NS, 'logo');
                    $feed->appendChild($logo);
                    $logo->appendChild($document->createTextNode(self::stringify($feedValue)));
                }
            } elseif ($feedKey === 'uri') {
                if ((bool) $feedValue === true) {
                    $linkAlternate = $document->createElementNS(self::ATOM_NS, 'link');
                    $feed->appendChild($linkAlternate);
                    $linkAlternate->setAttribute('rel', 'alternate');
                    $linkAlternate->setAttribute('type', 'text/html');
                    $linkAlternate->setAttribute('href', self::stringify($feedValue));

                    $linkSelf = $document->createElementNS(self::ATOM_NS, 'link');
                    $feed->appendChild($linkSelf);
                    $linkSelf->setAttribute('rel', 'self');
                    $linkSelf->setAttribute('type', 'application/atom+xml');
                    $linkSelf->setAttribute('href', $feedUrl);
                }
            } elseif ($feedKey === 'itunes') {
                $feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:itunes', self::ITUNES_NS);
                $itunesItems = is_array($feedValue) === true ? $feedValue : [];
                foreach ($itunesItems as $itunesKey => $itunesValue) {
                    $itunesProperty = $document->createElementNS(self::ITUNES_NS, self::stringify($itunesKey));
                    $feed->appendChild($itunesProperty);
                    $itunesProperty->appendChild($document->createTextNode(self::stringify($itunesValue)));
                }
            } else {
                $element = $document->createElementNS(self::ATOM_NS, $feedKey);
                $feed->appendChild($element);
                $element->appendChild($document->createTextNode(self::stringify($feedValue)));
            }
        }

        $idNode = $document->createElementNS(self::ATOM_NS, 'id');
        $feed->appendChild($idNode);
        $idNode->appendChild($document->createTextNode($feedUrl));

        $updatedNode = $document->createElementNS(self::ATOM_NS, 'updated');
        $feed->appendChild($updatedNode);
        $updatedNode->appendChild($document->createTextNode(gmdate(\DATE_ATOM, $feedUpdated)));

        $feedAuthor = 'RSS-Bridge';
        $authorNode = $document->createElementNS(self::ATOM_NS, 'author');
        $feed->appendChild($authorNode);
        $authorName = $document->createElementNS(self::ATOM_NS, 'name');
        $authorNode->appendChild($authorName);
        $authorName->appendChild($document->createTextNode($feedAuthor));

        foreach ($this->getItems() as $item) {
            $itemArray = $item->toArray();
            $entryTimestamp = $item->getTimestamp();
            $entryTitle = $item->getTitle();
            $entryContent = $item->getContent();
            $entryUri = $item->getURI();
            $entryID = '';

            $uid = $item->getUid();
            if ($uid !== null && $uid !== '') {
                $entryID = 'urn:sha1:' . $uid;
            }

            if ($entryID === '' && $entryUri !== null && $entryUri !== '') {
                $entryID = $entryUri;
            }

            if ($entryID === '') {
                $entryID = 'urn:sha1:' . hash('sha1', ($entryTitle ?? '') . ($entryContent ?? ''));
            }

            if ($entryTitle === null || $entryTitle === '') {
                $entryTitle = str_replace("\n", ' ', strip_tags($entryContent ?? ''));
                if (strlen($entryTitle) > 140) {
                    $wrapPos = strpos(wordwrap($entryTitle, 140), "\n");
                    if ($wrapPos !== false) {
                        $entryTitle = substr($entryTitle, 0, $wrapPos) . '...';
                    }
                }
            }

            if ($entryContent === null || $entryContent === '') {
                $entryContent = ' ';
            }

            $entry = $document->createElementNS(self::ATOM_NS, 'entry');
            $feed->appendChild($entry);

            $title = $document->createElementNS(self::ATOM_NS, 'title');
            $entry->appendChild($title);
            $title->setAttribute('type', 'html');
            $title->appendChild($document->createTextNode($entryTitle));

            // RFC 4287 requires atom:updated on every entry. Without an item
            // timestamp, fall back to the feed's stable lastModified anchor so
            // the feed stays valid and byte-stable. atom:published is optional
            // and only emitted when a real item timestamp exists.
            $updatedTimestamp = $entryTimestamp ?? $feedUpdated;
            $entryUpdated = $document->createElementNS(self::ATOM_NS, 'updated');
            $entry->appendChild($entryUpdated);
            $entryUpdated->appendChild($document->createTextNode(gmdate(\DATE_ATOM, $updatedTimestamp)));

            if ($entryTimestamp !== null) {
                $published = $document->createElementNS(self::ATOM_NS, 'published');
                $entry->appendChild($published);
                $published->appendChild($document->createTextNode(gmdate(\DATE_ATOM, $entryTimestamp)));
            }

            $idElem = $document->createElementNS(self::ATOM_NS, 'id');
            $entry->appendChild($idElem);
            $idElem->appendChild($document->createTextNode($entryID));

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
                        $itunesEnclosure = $document->createElementNS(self::ATOM_NS, 'enclosure');
                        $entry->appendChild($itunesEnclosure);
                        $itunesEnclosure->setAttribute('url', $enclosureUrl);
                        $itunesEnclosure->setAttribute('length', self::stringify($enclosure['length'] ?? ''));
                        $itunesEnclosure->setAttribute('type', self::stringify($enclosure['type'] ?? ''));
                    }
                }
            } elseif ($entryUri !== null && $entryUri !== '') {
                $entryLinkAlternate = $document->createElementNS(self::ATOM_NS, 'link');
                $entry->appendChild($entryLinkAlternate);
                $entryLinkAlternate->setAttribute('rel', 'alternate');
                $entryLinkAlternate->setAttribute('type', 'text/html');
                $entryLinkAlternate->setAttribute('href', $entryUri);
            }

            $authorStr = $item->getAuthor();
            if ($authorStr !== null && $authorStr !== '') {
                $authorElem = $document->createElementNS(self::ATOM_NS, 'author');
                $entry->appendChild($authorElem);
                $authorNameElem = $document->createElementNS(self::ATOM_NS, 'name');
                $authorElem->appendChild($authorNameElem);
                $authorNameElem->appendChild($document->createTextNode($authorStr));
            }

            $content = $document->createElementNS(self::ATOM_NS, 'content');
            $content->setAttribute('type', 'html');
            $content->appendChild($document->createTextNode($entryContent));
            $entry->appendChild($content);

            foreach ($item->getEnclosures() as $enclosure) {
                $entryEnclosure = $document->createElementNS(self::ATOM_NS, 'link');
                $entry->appendChild($entryEnclosure);
                $entryEnclosure->setAttribute('rel', 'enclosure');
                $entryEnclosure->setAttribute('type', Url::parseMimeType($enclosure));
                $entryEnclosure->setAttribute('href', $enclosure);
            }

            foreach ($item->getCategories() as $category) {
                $entryCategory = $document->createElementNS(self::ATOM_NS, 'category');
                $entry->appendChild($entryCategory);
                $entryCategory->setAttribute('term', $category);
            }

            $thumbnailUrl = self::stringify($itemArray['thumbnail'] ?? null);
            if ($thumbnailUrl !== '') {
                $thumbnailElement = $document->createElementNS(self::MRSS_NS, 'media:thumbnail');
                $entry->appendChild($thumbnailElement);
                $thumbnailElement->setAttribute('url', $thumbnailUrl);
            }
        }

        $xml = $document->saveXml();
        if ($xml === false) {
            throw new \Exception('Failed to render Atom XML feed');
        }
        return $xml;
    }

    private static function stringify(mixed $value): string
    {
        return is_scalar($value) === true ? (string) $value : '';
    }
}
