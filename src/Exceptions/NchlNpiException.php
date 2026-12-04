<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Exceptions;

use RuntimeException;

/**
 * Base for every failure this package raises. Anything thrown by the client is
 * a NchlNpiException, so callers can catch one type and be safe.
 */
class NchlNpiException extends RuntimeException {}
