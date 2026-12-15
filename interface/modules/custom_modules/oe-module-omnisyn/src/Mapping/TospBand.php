<?php

/**
 * The TOSP bands the OmniSyn engine prices, and how a seeded procedure code names its band. The bands are read from
 * data/catalogue/manifest.json, which the converter derives from the "TOSP <band>" short texts of the procedure data,
 * so the vocabulary has one source.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class TospBand
{
    private const PREFIX = 'TOSP ';

    /**
     * @param list<string> $bands
     */
    public function __construct(public array $bands)
    {
    }

    /**
     * @throws \UnexpectedValueException when the manifest cannot be read or holds no list of bands
     */
    public static function load(string $manifestPath): self
    {
        $json = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
        if ($json === false) {
            throw new \UnexpectedValueException('The catalogue manifest cannot be read');
        }
        try {
            $manifest = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('The catalogue manifest is not valid JSON', 0, $e);
        }
        $listed = is_array($manifest) ? ($manifest['bands'] ?? null) : null;
        if (!is_array($listed) || $listed === []) {
            throw new \UnexpectedValueException('The catalogue manifest lists no bands');
        }
        $bands = [];
        foreach ($listed as $band) {
            if (!is_string($band)) {
                throw new \UnexpectedValueException('The catalogue manifest holds a band that is not text');
            }
            $bands[] = $band;
        }
        return new self($bands);
    }

    /**
     * The band named by a code's short text, or null when the text is not exactly "TOSP <band>" for a known band.
     */
    public function fromShortText(string $shortText): ?string
    {
        if (!str_starts_with($shortText, self::PREFIX)) {
            return null;
        }
        $band = substr($shortText, strlen(self::PREFIX));
        return in_array($band, $this->bands, true) ? $band : null;
    }
}
