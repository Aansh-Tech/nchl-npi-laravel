<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Exceptions;

/**
 * Credentials were rejected, or the request signature was not accepted
 * (NPI's E003 INVALID TOKEN).
 *
 * Not final: RefreshTokenExpired extends it as an internal signal.
 */
class AuthenticationException extends NchlNpiException {}
