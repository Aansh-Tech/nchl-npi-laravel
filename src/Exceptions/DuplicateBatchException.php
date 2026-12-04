<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Exceptions;

/**
 * The batch or instruction was already posted. Raised locally from the
 * reference store before a second debit can occur, and from NPI's own
 * duplicate code 99.
 */
class DuplicateBatchException extends NchlNpiException {}
