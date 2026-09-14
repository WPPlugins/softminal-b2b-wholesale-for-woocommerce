<?php

namespace SoftminalB2B\Framework\Validation;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thrown when validation fails. Carries a field => [messages] error bag and a
 * suggested HTTP status code (422 by default).
 */
class ValidationException extends \Exception
{
    /** @var array<string, array<int, string>> */
    private array $errors;

    private int $status;

    public function __construct(array $errors, string $message = 'The given data was invalid.', int $status = 422)
    {
        parent::__construct($message);
        $this->errors = $errors;
        $this->status = $status;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * The first error message across all fields, useful for a flash summary.
     */
    public function firstError(): ?string
    {
        foreach ($this->errors as $messages) {
            if (!empty($messages)) {
                return $messages[0];
            }
        }
        return null;
    }

    public function toWpError(): \WP_Error
    {
        return new \WP_Error(
            'validation_failed',
            $this->getMessage(),
            [
                'status' => $this->status,
                'errors' => $this->errors,
            ]
        );
    }
}
