<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** Email address, sanitized and format-validated. */
class EmailField extends AbstractField
{
    public function type(): string
    {
        return 'email';
    }

    protected function inputType(): string
    {
        return 'email';
    }

    public function sanitize($raw, array $field)
    {
        return sanitize_email(wp_unslash((string) $raw));
    }

    public function validate($value, array $field): ?string
    {
        $error = parent::validate($value, $field);

        if ($error !== null) {
            return $error;
        }

        if ($value !== '' && !is_email($value)) {
            return __('Please enter a valid email address.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }
}
