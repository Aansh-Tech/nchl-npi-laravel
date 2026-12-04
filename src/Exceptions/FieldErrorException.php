<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Exceptions;

/**
 * NPI rejected the request at the field level (E007 TECHNICAL VALIDATION FAILED).
 * The per-field messages are usually the entire diagnostic.
 */
class FieldErrorException extends NchlNpiException
{
    /**
     * @param  list<array{field: string, message: string}>  $fieldErrors
     */
    public function __construct(
        string $message,
        int $code = 0,
        private readonly array $fieldErrors = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return list<array{field: string, message: string}>
     */
    public function fieldErrors(): array
    {
        return $this->fieldErrors;
    }

    /**
     * Field path → message, for easy merging into a Laravel validation bag.
     *
     * @return array<string, string>
     */
    public function toValidationArray(): array
    {
        $errors = [];

        foreach ($this->fieldErrors as $error) {
            $errors[$error['field']] = $error['message'];
        }

        return $errors;
    }
}
