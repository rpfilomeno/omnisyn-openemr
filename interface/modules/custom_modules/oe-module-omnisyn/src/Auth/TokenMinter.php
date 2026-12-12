<?php

/**
 * Mints one short-lived HS256 acting-user token per request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

use OpenEMR\Modules\OmniSyn\Settings\Defaults;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use Psr\Clock\ClockInterface;

final readonly class TokenMinter
{
    private const HEADER = '{"alg":"HS256","typ":"JWT"}';

    public function __construct(
        private ClockInterface $clock,
        private JtiGeneratorInterface $jti,
    ) {
    }

    /**
     * A new token for every HTTP request. It is never stored, cached or logged.
     */
    public function mint(ActingUser $user, OmniSynSettings $settings): string
    {
        $issuedAt = $this->clock->now()->getTimestamp() - Defaults::TOKEN_BACKDATE_SECONDS;
        // Closed claim list: nothing else is ever added.
        $claims = [
            'iss' => $settings->integrationId,
            'sub' => $user->userId,
            'role' => $user->role->value,
            'facility' => $user->facilityToken,
            'jti' => $this->jti->next(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + Defaults::TOKEN_LIFETIME_SECONDS,
        ];
        $signingInput = Base64Url::encode(self::HEADER)
            . '.' . Base64Url::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $signature = hash_hmac('sha256', $signingInput, $settings->integrationKey, true);
        return $signingInput . '.' . Base64Url::encode($signature);
    }
}
