<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * The metadata of an EPUB e-book: its package document (the OPF file named
 * by META-INF/container.xml) and the files that reading and shopping
 * applications add to the archive.
 *
 * Kept in the <metadata> element of the package document, because readers
 * need them and EPUB requires them:
 * - the identifier the package names as unique-identifier, the titles and
 *   the languages;
 * - dcterms:modified (EPUB 3) and the cover image reference (EPUB 2);
 * - the properties that tell readers how to show the book: fixed layout,
 *   orientation, spreads, media overlays, writing mode, reader-specific
 *   layout options and the accessibility description;
 * - every identifier when the archive has obfuscated fonts
 *   (META-INF/encryption.xml), because the key of some obfuscation
 *   methods is an identifier other than the unique one;
 * - with the copyright setting on, the creators and the rights statement,
 *   with their refinements (role, file-as...).
 * Removed: contributors (often the person who made the file), publisher,
 * dates, subjects, description, other identifiers (library and shop ids),
 * sources and every other <meta> (editing software, calibre data, series,
 * ratings, user tags...) and <link> element.
 *
 * Files removed from the archive: iTunesMetadata.plist (Apple Books
 * purchase data: account, name, purchase date) and the calibre bookmarks.
 */
final class EpubPackage
{
    public const MIME_TYPE = 'application/epub+zip';

    private const OPF_NS = 'http://www.idpf.org/2007/opf';
    private const DC_NS = 'http://purl.org/dc/elements/1.1/';
    private const CONTAINER_NS = 'urn:oasis:names:tc:opendocument:xmlns:container';

    /** Archive entries that only hold personal data of the reader. */
    public const PERSONAL_ENTRIES = ['iTunesMetadata.plist', 'iTunesMetadata-original.plist', 'META-INF/calibre_bookmarks.txt'];

    /** Entry that lists the encrypted or obfuscated files of the archive. */
    public const ENCRYPTION_ENTRY = 'META-INF/encryption.xml';

    /**
     * Prefixes of EPUB 3 meta properties that change how the book is shown
     * or read aloud (rendition:layout, media:duration, schema:accessMode...).
     */
    private const RENDERING_PROPERTY_PREFIXES = ['rendition:', 'media:', 'ibooks:', 'schema:', 'a11y:'];

    /** EPUB 2 / reader meta names that change how the book is shown. */
    private const RENDERING_META_NAMES = [
        'cover', 'fixed-layout', 'original-resolution', 'book-type', 'orientation-lock', 'primary-writing-mode',
        'RegionMagnification', 'zero-gutter', 'zero-margin',
    ];

    /** Entry that holds a digital signature of the publication. */
    public const SIGNATURE_ENTRY = 'META-INF/signatures.xml';

    /**
     * Path of the package document named by META-INF/container.xml.
     *
     * @throws CleanerException when the container file cannot be read
     */
    public static function packagePath(string $containerXml): string
    {
        $doc = self::load($containerXml, 'Invalid EPUB container file.');
        foreach ($doc->getElementsByTagNameNS(self::CONTAINER_NS, 'rootfile') as $rootFile) {
            /** @var DOMElement $rootFile */
            $path = ltrim($rootFile->getAttribute('full-path'), '/');
            $type = $rootFile->getAttribute('media-type');
            if ($path !== '' && ($type === '' || $type === 'application/oebps-package+xml')) {
                return $path;
            }
        }

        throw new CleanerException('EPUB container file without package document.');
    }

    /**
     * The package document without the removed metadata, or null when it
     * holds nothing to remove.
     *
     * @return array{0: string|null, 1: array<string, string>} new content and removed fields
     * @throws CleanerException when the package document cannot be read safely
     */
    public static function clean(string $xml, bool $keepCopyright, bool $keepIdentifiers = false): array
    {
        $doc = self::load($xml, 'Invalid EPUB package document.');
        $package = $doc->documentElement;
        $metadata = null;
        foreach ($package->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'metadata') {
                $metadata = $child;
                break;
            }
        }
        if ($metadata === null) {
            throw new CleanerException('EPUB package document without metadata.');
        }

        // EPUB 2 files may still wrap the metadata in dc-metadata and
        // x-metadata elements (OPF 1.2).
        $containers = [$metadata];
        foreach ($metadata->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->localName, ['dc-metadata', 'x-metadata'], true)) {
                $containers[] = $child;
            }
        }

        $uniqueId = $package->getAttribute('unique-identifier');
        $items = [];
        foreach ($containers as $container) {
            foreach (iterator_to_array($container->childNodes) as $child) {
                if ($child instanceof DOMElement && !in_array($child, $containers, true)) {
                    $items[] = $child;
                } elseif ($child instanceof DOMComment) {
                    $items[] = $child;
                }
            }
        }

        // First the elements kept for themselves, then the refinements of these.
        $kept = [];
        $keptIds = [];
        $firstIdentifier = true;
        foreach ($items as $i => $item) {
            if (!$item instanceof DOMElement) {
                continue;
            }
            if ($item->hasAttribute('refines')) {
                // Durations of media overlays and other rendering
                // properties refine items of the manifest, not metadata.
                if (self::isRenderingProperty($item->getAttribute('property'))) {
                    $kept[$i] = true;
                }
                continue;
            }
            if (self::keep($item, $uniqueId, $keepCopyright, $firstIdentifier, $keepIdentifiers)) {
                $kept[$i] = true;
                if ($item->getAttribute('id') !== '') {
                    $keptIds[$item->getAttribute('id')] = true;
                }
            }
            if ($item->namespaceURI === self::DC_NS && $item->localName === 'identifier') {
                $firstIdentifier = false;
            }
        }
        foreach ($items as $i => $item) {
            if ($item instanceof DOMElement && $item->hasAttribute('refines')
                && isset($keptIds[ltrim($item->getAttribute('refines'), '#')])) {
                $kept[$i] = true;
            }
        }

        $fields = [];
        $changed = false;
        foreach ($items as $i => $item) {
            if (isset($kept[$i])) {
                continue;
            }
            if ($item instanceof DOMElement) {
                $name = 'EPUB:' . self::fieldName($item);
                $value = trim($item->textContent !== '' ? $item->textContent : $item->getAttribute('content'));
                if (count($fields) < 200 || isset($fields[$name])) {
                    $fields[$name] = isset($fields[$name]) && $value !== '' && $fields[$name] !== '' ? $fields[$name] . '; ' . $value : ($value !== '' ? $value : ($fields[$name] ?? ''));
                }
            }
            self::removeWithSpace($item);
            $changed = true;
        }
        if (!$changed) {
            return [null, []];
        }
        $out = $doc->saveXML();
        if ($out === false) {
            throw new InternalErrorException('Cannot write the EPUB package document.');
        }

        return [$out, $fields];
    }

    private static function keep(DOMElement $item, string $uniqueId, bool $keepCopyright, bool $firstIdentifier, bool $keepIdentifiers): bool
    {
        if ($item->namespaceURI === self::DC_NS) {
            return match ($item->localName) {
                'title', 'language' => true,
                'identifier' => $keepIdentifiers || ($uniqueId !== '' ? $item->getAttribute('id') === $uniqueId : $firstIdentifier),
                'creator', 'rights' => $keepCopyright,
                default => false,
            };
        }
        if ($item->localName === 'meta' && in_array($item->namespaceURI, [self::OPF_NS, null, ''], true)) {
            $property = $item->getAttribute('property');
            if ($property !== '') {
                return $property === 'dcterms:modified' || self::isRenderingProperty($property);
            }

            return in_array($item->getAttribute('name'), self::RENDERING_META_NAMES, true);
        }

        return false;
    }

    private static function isRenderingProperty(string $property): bool
    {
        foreach (self::RENDERING_PROPERTY_PREFIXES as $prefix) {
            if (str_starts_with($property, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function fieldName(DOMElement $item): string
    {
        if ($item->localName === 'meta') {
            return $item->getAttribute('property') ?: ($item->getAttribute('name') ?: 'meta');
        }
        if ($item->localName === 'link') {
            return 'link:' . ($item->getAttribute('rel') ?: 'link');
        }

        return $item->nodeName;
    }

    /**
     * Removes a node and the indentation before it, so that the package
     * document keeps a tidy layout.
     */
    private static function removeWithSpace(DOMNode $node): void
    {
        $previous = $node->previousSibling;
        if ($previous !== null && $previous->nodeType === XML_TEXT_NODE && trim((string)$previous->nodeValue) === '') {
            $previous->parentNode?->removeChild($previous);
        }
        $node->parentNode?->removeChild($node);
    }

    private static function load(string $xml, string $error): DOMDocument
    {
        if (stripos($xml, '<!ENTITY') !== false) {
            throw new CleanerException('EPUB files with entity declarations are not supported.');
        }
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = true;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || !$doc->documentElement instanceof DOMElement) {
            throw new CleanerException($error);
        }

        return $doc;
    }
}
