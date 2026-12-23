<?php

/**
 * Held-out fixtures for plan omnisyn-panel-design-match: response bodies shaped like the recorded S31 (SI-09) answer
 * of the OmniSyn API, and a renderer that decodes a body and presents it with the real ResultPresenter and Twig.
 * Synthetic data only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use DOMElement;
use OpenEMR\Modules\OmniSyn\Client\Dto\Checked;
use OpenEMR\Modules\OmniSyn\Client\ResponseDecoder;
use OpenEMR\Modules\OmniSyn\Web\PanelContext;
use OpenEMR\Modules\OmniSyn\Web\PresentedResult;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;

final class PanelFixtures
{
    public const MARKUP = '<script>x</script>"';

    /**
     * The S31 oncology answer: MAF 1120 taken off a gross of 3500, employer 2000, shield 361, MediSave 19.
     *
     * @param array<string, mixed> $overrides top-level keys replaced as a whole
     * @return array<string, mixed>
     */
    public static function s31(array $overrides = []): array
    {
        return array_merge([
            'status' => 'ADVISORY',
            'err_codes' => ['ERR-33'],
            'si_template' => 'SI-09',
            'settlement' => [
                'corp' => 2000, 'subsidy' => 0, 'ip' => 361, 'medisave' => 19, 'cash' => 0, 'total' => 2380,
                'known_total_sgd' => 2380, 'prevented_leakage_sgd' => 0,
            ],
            'as_of' => '2026-11-27',
            'provenance' => 'RULE_AS_OF=2026-11-27',
            'claim_ref' => 'CLM-DEMO-0031',
            'encounter_ref' => 'ENC-0123456789abcdef01234567',
            'source' => 'OPENEMR',
            'detail' => [
                'maf_applied_sgd' => 1120,
                'gross_before_maf' => 3500,
                'employer_plan' => null,
                'ip_ceiling' => ['plan_id' => 'IP-AIA-BLITE', 'plan_name' => 'HealthShield Gold Max B Lite'],
            ],
            'advisories' => [
                self::advisory('INDICATION-AMBIGUOUS', 'Indication is ambiguous, confirm it with the doctor'),
                self::advisory('INDICATION-AMBIGUOUS', 'Second line of the same code'),
                self::advisory('MAF-APPLIED', 'MAF was applied first'),
            ],
        ], $overrides);
    }

    /**
     * A CLEARED answer in the shape of S01: no MAF, no detail.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function s01(array $overrides = []): array
    {
        return array_merge([
            'status' => 'CLEARED',
            'err_codes' => [],
            'si_template' => 'SI-01',
            'settlement' => [
                'corp' => 2200, 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 2200,
                'known_total_sgd' => 2200, 'prevented_leakage_sgd' => 0,
            ],
            'as_of' => '2026-11-27',
            'provenance' => 'RULE_AS_OF=2026-11-27',
            'claim_ref' => 'CLM-DEMO-0001',
            'encounter_ref' => 'ENC-0123456789abcdef01234567',
            'source' => 'OPENEMR',
        ], $overrides);
    }

    /**
     * @return array{code: string, message: string, checklist: list<string>, recommendation: null, resolution: string}
     */
    public static function advisory(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message, 'checklist' => [], 'recommendation' => null, 'resolution' => 'ADVISORY'];
    }

    /**
     * @param array<string, int|float|null> $values keys corp, subsidy, ip, medisave, cash, total
     * @return array<string, mixed>
     */
    public static function settlement(array $values): array
    {
        return $values + [
            'corp' => 0, 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 0,
            'known_total_sgd' => 0, 'prevented_leakage_sgd' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function present(array $body, ?PanelContext $context = null): PresentedResult
    {
        $result = (new ResponseDecoder())->claim($body);
        $presenter = new ResultPresenter(TwigFactory::create());
        return $presenter->present(new Checked($result), [], $context);
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function html(array $body, ?PanelContext $context = null): string
    {
        return self::present($body, $context)->html;
    }

    /**
     * The step circles of the table, in order, as `[key => text]` pairs in a list.
     *
     * @return list<array{key: string, text: string}>
     */
    public static function steps(string $html): array
    {
        $out = [];
        foreach (PanelDom::find(PanelDom::xpath($html), '//table[' . PanelDom::cls('omnisyn-settlement') . ']//*[' . PanelDom::cls('omnisyn-step') . ']') as $node) {
            $key = '';
            foreach (preg_split('/\s+/', $node->getAttribute('class')) ?: [] as $class) {
                if (str_starts_with($class, 'omnisyn-step--')) {
                    $key = substr($class, strlen('omnisyn-step--'));
                }
            }
            $out[] = ['key' => $key, 'text' => PanelDom::nodeText($node)];
        }
        return $out;
    }

    /**
     * The four cells (step, payer, what the counter does, amount) of the body row whose step circle carries the key.
     *
     * @return list<DOMElement>|null
     */
    public static function rowCells(string $html, string $key): ?array
    {
        $xp = PanelDom::xpath($html);
        $circles = PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']//*[' . PanelDom::cls('omnisyn-step--' . $key) . ']');
        if ($circles === []) {
            return null;
        }
        $rows = PanelDom::find($xp, 'ancestor::tr[1]', $circles[0]);
        if ($rows === []) {
            return null;
        }
        return PanelDom::find($xp, './th|./td', $rows[0]);
    }

    /**
     * @return list<array{key: string, width: string}>
     */
    public static function segments(string $html): array
    {
        $out = [];
        foreach (PanelDom::find(PanelDom::xpath($html), '//*[@data-omnisyn-segment]') as $node) {
            $out[] = ['key' => $node->getAttribute('data-omnisyn-segment'), 'width' => $node->getAttribute('data-omnisyn-width')];
        }
        return $out;
    }

    public static function css(): string
    {
        return (string) file_get_contents(PanelDom::moduleDir() . '/public/css/omnisyn.css');
    }
}
