<?php

namespace App\Modules\Shared\Exceptions;

use RuntimeException;

/**
 * Thrown by domain actions when a request is well-formed but breaks a business
 * rule (e.g. "you cannot deactivate your own account"). Rendered as HTTP 422
 * with a stable machine-readable code.
 */
class BusinessRuleViolation extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  optional field-level errors
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = 'BUSINESS_RULE_VIOLATION',
        public readonly array $errors = [],
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
