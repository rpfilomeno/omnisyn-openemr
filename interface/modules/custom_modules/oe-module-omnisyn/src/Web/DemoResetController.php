<?php

/**
 * POST-only endpoint of the "Reset demo" button. Checks, in order: admin access, startup, method, demo flag, CSRF,
 * typed confirmation, and that the admin is not itself a demo account; only then does it reset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetOutcome;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetRunner;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use OpenEMR\Modules\OmniSyn\Provision\DemoUser;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class DemoResetController
{
    /** What the admin types; shown untranslated so the label can say what to type. */
    public const CONFIRM_PHRASE = 'RESET DEMO';

    public function __construct(
        private AccessGateInterface $gate,
        private DemoResetRunner $runner,
        private DemoResetMode $mode,
        private Environment $twig,
        private LoggerInterface $logger,
        private bool $startupFailed = false,
    ) {
    }

    public function handle(Request $request): Response
    {
        if (!$this->gate->mayManage()) {
            return $this->denied();
        }
        if ($this->startupFailed) {
            return new Response($this->twig->render('omnisyn/startup_failed.html.twig'), Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        if ($this->mode === DemoResetMode::Off) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->gate->csrfValid($request->request->getString('csrf_token_form'))) {
            return $this->denied();
        }
        if ($request->request->getString('confirm') !== self::CONFIRM_PHRASE) {
            return $this->page('confirm', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user = $this->gate->currentUser();
        if ($user === null) {
            return $this->denied();
        }
        $demoNames = array_map(static fn(DemoUser $demo): string => $demo->username, DemoUsers::all());
        if (in_array($user->username, $demoNames, true)) {
            return $this->page('demo_user', Response::HTTP_CONFLICT);
        }
        try {
            $outcome = $this->runner->reset($user->username);
        } catch (CryptoGenException | DbalException | \JsonException | \RuntimeException | \Random\RandomException $e) {
            // The class only: the message can carry SQL, paths or bound values and never reaches the page or the log.
            $this->logger->error('OmniSyn demo reset raised an error', ['exception_class' => $e::class]);
            return $this->page('failed', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return $this->present($outcome);
    }

    private function present(DemoResetOutcome $outcome): Response
    {
        return match ($outcome->status) {
            DemoResetStatus::Done => $this->page('done', Response::HTTP_OK, $outcome),
            DemoResetStatus::AlreadyRunning => $this->page('running', Response::HTTP_CONFLICT),
            DemoResetStatus::Refused => $this->page('refused', Response::HTTP_CONFLICT, $outcome),
            DemoResetStatus::Failed => $this->page('failed', Response::HTTP_INTERNAL_SERVER_ERROR),
        };
    }

    private function page(string $state, int $status, ?DemoResetOutcome $outcome = null): Response
    {
        $refusal = $outcome?->refusal;
        return new Response($this->twig->render('omnisyn/demo_reset_result.html.twig', [
            'state' => $state,
            'result' => $outcome?->result,
            'refusal' => $refusal->value ?? '',
            'csrf' => $state === 'confirm' ? $this->gate->csrfToken() : '',
            'confirmPhrase' => self::CONFIRM_PHRASE,
        ]), $status);
    }

    private function denied(): Response
    {
        return new Response($this->twig->render('omnisyn/denied.html.twig'), Response::HTTP_FORBIDDEN);
    }
}
