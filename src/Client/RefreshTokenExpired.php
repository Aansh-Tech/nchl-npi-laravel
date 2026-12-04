<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Exceptions\AuthenticationException;

/**
 * Internal signal: the refresh token itself is no longer accepted, so the
 * password grant has to run again. Never escapes the TokenProvider.
 *
 * @internal
 */
final class RefreshTokenExpired extends AuthenticationException {}
