<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class LedgerRuleException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'ledger_rule_violation',
        public readonly array $errors = [],
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'errors' => (object) $this->errors,
        ] + $this->extra, $this->status);
    }

    public function report(): bool
    {
        return true; // business-rule rejection, not a server error
    }
}