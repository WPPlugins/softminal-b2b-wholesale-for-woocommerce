<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A password the applicant chooses. Never run through sanitize_text_field —
 * that would silently strip valid characters; passwords are kept verbatim and
 * only length-checked. Maps to the reserved WP `user_pass` field.
 */
class PasswordField extends AbstractField
{
    public function type(): string
    {
        return 'password';
    }

    protected function inputType(): string
    {
        return 'password';
    }

    public function sanitize($raw, array $field)
    {
        // Keep every character; only strip WP's request slashes.
        return (string) wp_unslash($raw);
    }

    public function validate($value, array $field): ?string
    {
        $error = parent::validate($value, $field);

        if ($error !== null) {
            return $error;
        }

        $rules = isset($field['validation']) && is_array($field['validation']) ? $field['validation'] : [];
        $min = isset($rules['min']) && $rules['min'] !== '' ? (int) $rules['min'] : 0;

        if ($value !== '' && $min > 0 && strlen($value) < $min) {
            /* translators: %d: minimum character count */
            return sprintf(__('Password must be at least %d characters.', 'softminal-b2b-wholesale-for-woocommerce'), $min);
        }

        return null;
    }

    public function render(array $field, $value = ''): string
    {
        // Never echo a password value back into the markup.
        return parent::render($field, '');
    }
}
