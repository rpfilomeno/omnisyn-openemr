<?php

/**
 * Admin settings page: show, validate, save. The integration key is write only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Outbox\OutboxRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class SettingsController
{
    /**
     * @param \Closure(): list<string> $groupTitles ACL group titles
     */
    public function __construct(
        private AccessGateInterface $gate,
        private SettingsRepositoryInterface $settings,
        private OutboxRepositoryInterface $outbox,
        private Environment $twig,
        private \Closure $groupTitles,
        private string $assetVersion = '',
        private bool $startupFailed = false,
        private DemoResetMode $resetMode = DemoResetMode::Off,
    ) {
    }

    public function handle(Request $request): Response
    {
        if (!$this->gate->mayManage()) {
            return new Response($this->twig->render('omnisyn/denied.html.twig'), Response::HTTP_FORBIDDEN);
        }
        if ($this->startupFailed) {
            return new Response($this->twig->render('omnisyn/startup_failed.html.twig'), Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $errors = [];
        $saved = false;
        if ($request->isMethod('POST')) {
            if (!$this->gate->csrfValid($request->request->getString('csrf_token_form'))) {
                return new Response($this->twig->render('omnisyn/denied.html.twig'), Response::HTTP_FORBIDDEN);
            }
            $input = (new SettingsValidator(($this->groupTitles)(), $this->settings->hasIntegrationKey()))->parse($request);
            $errors = $input->errors;
            if ($errors === []) {
                $this->settings->save($input->values, $input->integrationKey);
                $saved = true;
            }
        }
        $current = $this->settings->load();
        return new Response($this->twig->render('omnisyn/settings.html.twig', [
            'csrf' => $this->gate->csrfToken(),
            'settings' => $current,
            'keyIsSet' => $this->settings->hasIntegrationKey(),
            'roles' => $this->roleRows($current),
            'residencyMapText' => $this->mapText($current->residencyMap),
            'overridesText' => $this->mapText($this->stringKeys($current->patientTokenOverrides)),
            'tospText' => implode(', ', $current->tospCodeTypes),
            'errors' => $errors,
            'saved' => $saved,
            'assetVersion' => $this->assetVersion,
            'stats' => $this->outbox->stats(),
            // The settings gate above already passed, so the button needs only the demo flag.
            'showDemoReset' => $this->resetMode === DemoResetMode::On,
            'confirmPhrase' => DemoResetController::CONFIRM_PHRASE,
        ]));
    }

    /**
     * @return list<array{group: string, role: string}>
     */
    private function roleRows(OmniSynSettings $current): array
    {
        $rows = [];
        foreach (($this->groupTitles)() as $group) {
            $rows[] = ['group' => $group, 'role' => $current->roleMap[$group] ?? ''];
        }
        return $rows;
    }

    /**
     * @param array<string, string> $map
     */
    private function mapText(array $map): string
    {
        $lines = [];
        foreach ($map as $key => $value) {
            $lines[] = $key . '=' . $value;
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<array-key, string> $map
     * @return array<string, string>
     */
    private function stringKeys(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            $out[(string) $key] = $value;
        }
        return $out;
    }
}
