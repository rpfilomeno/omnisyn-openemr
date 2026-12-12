<?php

/**
 * Runs a scripted response through the client and the presenter, returning the rendered view.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class PresenterRig
{
    /**
     * @param array<string, mixed> $named
     */
    public static function harness(TestCase $case, array $named = []): Harness
    {
        $h = new Harness($case, $named);
        $h->wire->with(TwigFactory::create());
        return $h;
    }

    /**
     * Sends one validate through the client with the scripted response, then presents the outcome.
     *
     * @return array{html: string, blocks: bool, needs_confirm: bool|null, outcome: object}
     */
    public static function present(Harness $h, ResponseInterface|Throwable $response): array
    {
        $h->http->enqueue($response);
        return self::presentNext($h);
    }

    /**
     * Presents the result of the next validate, using whatever the harness already has scripted.
     *
     * @return array{html: string, blocks: bool, needs_confirm: bool|null, outcome: object}
     */
    public static function presentNext(Harness $h): array
    {
        $outcome = $h->validate(Fixtures::validateBody());
        $presenter = $h->wire->make(ResultPresenter::class);
        $result = null;
        foreach (['present', 'render', '__invoke'] as $method) {
            if (method_exists($presenter, $method)) {
                $result = $h->wire->invoke($presenter, $method, [$outcome]);
                break;
            }
        }
        if ($result === null) {
            throw new \OutOfBoundsException('ResultPresenter has none of present/render/__invoke');
        }

        if (is_string($result)) {
            return ['html' => $result, 'blocks' => false, 'needs_confirm' => null, 'outcome' => $outcome];
        }
        $html = null;
        foreach (['html', 'fragment', 'body', 'content'] as $name) {
            if (Probe::has($result, $name)) {
                $html = Probe::get($result, $name);
                break;
            }
        }
        $blocks = Probe::get($result, 'blocks');
        $needs = Probe::has($result, 'needs_confirm') ? Probe::get($result, 'needs_confirm') : null;
        if (!is_string($html)) {
            throw new \UnexpectedValueException('presenter result exposes no html string');
        }
        if (!is_bool($blocks)) {
            throw new \UnexpectedValueException('presenter result exposes no boolean blocks');
        }
        return ['html' => $html, 'blocks' => $blocks, 'needs_confirm' => is_bool($needs) ? $needs : null, 'outcome' => $outcome];
    }

    /**
     * @param array<string, mixed> $claim
     * @return array{html: string, blocks: bool, needs_confirm: bool|null, outcome: object}
     */
    public static function claim(TestCase $case, string $status, array $claim = []): array
    {
        $h = self::harness($case);
        return self::present($h, FakeHttpClient::json(200, Fixtures::claim($status, $claim)));
    }
}
