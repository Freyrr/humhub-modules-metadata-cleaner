<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

/**
 * Gathers the copyright information of every EXIF, XMP and IPTC block of a
 * file and merges it into one new block of each type, so that a file never
 * ends up with two blocks of the same type (for example a block this module
 * wrote and one an editor added later).
 *
 * The cleaners register each metadata block they remove, then ask for the
 * merged block. When a file holds a single block of a type that is already
 * exactly the merged block (written by this module), that block can stay as
 * it is and is not counted as removed.
 */
final class CopyrightCollector
{
    public const EXIF = 'exif';
    public const XMP = 'xmp';
    public const IPTC = 'iptc';

    /** @var array<string, list<array{raw: string, index: int, slot: int, fields: string[]}>> */
    private array $sources = [self::EXIF => [], self::XMP => [], self::IPTC => []];

    private ?int $orientation = null;
    /** @var array<int, string> */
    private array $tags = [];
    /** @var string[] */
    private array $packets = [];
    /** @var array{charset: string, datasets: list<array{0: int, 1: string}>} */
    private array $iptc = ['charset' => '', 'datasets' => []];

    public function __construct(private readonly bool $keepOrientation)
    {
    }

    /**
     * @param string $tiff the TIFF structure of the block
     * @param string $raw what the block holds in the file, compared with the merged block
     * @param int $index index of the block in the cleaner's list of removed blocks
     * @param int $slot where the block was in the cleaner's output, to keep it there
     */
    public function addExif(string $tiff, string $raw, int $index, int $slot): void
    {
        $orientation = $this->keepOrientation ? TiffHeader::orientation($tiff) : null;
        $tags = CopyrightKeeper::exifTags($tiff);
        $this->sources[self::EXIF][] = ['raw' => $raw, 'index' => $index, 'slot' => $slot,
            'fields' => CopyrightKeeper::exifFieldNames($orientation !== null && $orientation !== 1, $tags)];
        if ($this->keepOrientation && $this->orientation === null) {
            $this->orientation = $orientation;
        }
        // The first value found for each tag wins.
        $this->tags += $tags;
    }

    public function addXmp(string $packet, string $raw, int $index, int $slot): void
    {
        $this->sources[self::XMP][] = ['raw' => $raw, 'index' => $index, 'slot' => $slot,
            'fields' => CopyrightKeeper::buildXmp($packet)[1] ?? []];
        $this->packets[] = $packet;
    }

    /**
     * @param string $payload Photoshop resource block or raw IIM data
     */
    public function addIptc(string $payload, string $raw, int $index, int $slot): void
    {
        $found = CopyrightKeeper::iptcDatasets($payload);
        if ($found['datasets'] !== [] && $this->iptc['datasets'] !== [] && $found['charset'] !== $this->iptc['charset']) {
            // Text in another character set would be shown wrongly under the
            // charset of the merged block: it is not kept (removed as before).
            $found['datasets'] = [];
        }
        $this->sources[self::IPTC][] = ['raw' => $raw, 'index' => $index, 'slot' => $slot,
            'fields' => CopyrightKeeper::iptcFieldNames($found)];
        if ($found['datasets'] === []) {
            return;
        }
        if ($this->iptc['datasets'] === []) {
            $this->iptc['charset'] = $found['charset'];
        }
        $have = array_column($this->iptc['datasets'], 0);
        foreach ($found['datasets'] as $dataset) {
            // The datasets of the first block that has a given dataset win
            // (By-line can repeat inside one block).
            if (!in_array($dataset[0], $have, true)) {
                $this->iptc['datasets'][] = $dataset;
            }
        }
    }

    /**
     * The merged TIFF block, or null when there is nothing to keep.
     * The Orientation tag is written only when asked for and not 1.
     */
    public function exif(bool $withOrientation = true): ?string
    {
        $orientation = $withOrientation && $this->orientation !== 1 ? $this->orientation : null;

        return CopyrightKeeper::buildExif($orientation, $this->tags);
    }

    /**
     * @return array{0: string, 1: string[]}|null the merged XMP packet and its field names
     */
    public function xmp(): ?array
    {
        return $this->packets === [] ? null : CopyrightKeeper::buildXmp($this->packets);
    }

    /**
     * @return array{charset: string, datasets: list<array{0: int, 1: string}>}
     */
    public function iptc(): array
    {
        return $this->iptc;
    }

    /**
     * Names of the kept fields of a type, for the log.
     *
     * @return string[]
     */
    public function fieldNames(string $type, bool $withOrientation = true): array
    {
        return match ($type) {
            self::EXIF => CopyrightKeeper::exifFieldNames(
                $withOrientation && $this->orientation !== null && $this->orientation !== 1,
                $this->tags,
            ),
            self::XMP => $this->xmp()[1] ?? [],
            self::IPTC => CopyrightKeeper::iptcFieldNames($this->iptc),
        };
    }

    /**
     * @return list<array{raw: string, index: int, slot: int, fields: string[]}>
     */
    public function sources(string $type): array
    {
        return $this->sources[$type];
    }

    /**
     * The only block of a type when it already holds exactly $built: it can
     * stay where it is.
     *
     * @return array{raw: string, index: int, slot: int, fields: string[]}|null
     */
    public function unchangedSource(string $type, ?string $built): ?array
    {
        $sources = $this->sources[$type];

        return $built !== null && count($sources) === 1 && $sources[0]['raw'] === $built ? $sources[0] : null;
    }

    /**
     * Settles one type: either the single, already merged block stays in
     * place, or the merged block must be inserted and the kept fields are
     * marked on the removed blocks.
     *
     * @param string|null $built the merged block as it would be written in the file
     * @param array<int, string> $out the cleaner's output; a block that stays is put back in its slot
     * @param MetadataBlock[] $removed the cleaner's removed blocks; a block that stays is unset
     * @param string[] $fields names of the kept fields
     * @return string|null the block to insert, or null
     */
    public function settle(string $type, ?string $built, array &$out, array &$removed, array $fields): ?string
    {
        $same = $this->unchangedSource($type, $built);
        if ($same !== null) {
            $out[$same['slot']] = $same['raw'];
            unset($removed[$same['index']]);

            return null;
        }
        if ($built === null) {
            return null;
        }
        // Each removed block lists only the kept fields it held itself.
        foreach ($this->sources[$type] as $source) {
            CopyrightKeeper::markKept($removed, $source['index'], array_values(array_intersect($fields, $source['fields'])));
        }

        return $built;
    }
}
