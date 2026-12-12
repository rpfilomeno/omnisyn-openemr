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
    public function create(OmniSynSettings $settings): ClientInterface
    {
        $seconds = $settings->timeoutMs / 1000;
        return new Client([
            'timeout' => $seconds,
            'connect_timeout' => $seconds,
            'http_errors' => false,
            'allow_redirects' => false,
        ]);
    }
}
