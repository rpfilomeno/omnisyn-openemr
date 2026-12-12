<?php

/**
 * Builds the PSR-18 transport from settings: timeouts set, HTTP errors not thrown, no redirects.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use GuzzleHttp\Client;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use Psr\Http\Client\ClientInterface;

final class HttpClientFactory
{
    /**
     * Upper bound for the connect phase, whatever the overall timeout is set to.
     */
    public const MAX_CONNECT_TIMEOUT_SECONDS = 3.0;

    public function create(OmniSynSettings $settings): ClientInterface
    {
        return new Client($this->options($settings));
    }

    /**
     * The Guzzle options the transport is built with.
     *
     * @return array{timeout: float, connect_timeout: float, http_errors: false, allow_redirects: false}
     */
    public function options(OmniSynSettings $settings): array
    {
        $seconds = $settings->timeoutMs / 1000.0;
        return [
            'timeout' => $seconds,
            'connect_timeout' => min($seconds, self::MAX_CONNECT_TIMEOUT_SECONDS),
            'http_errors' => false,
            'allow_redirects' => false,
        ];
    }
}
