<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A numeric value, optionally bounded by validation.min / validation.max. */
class NumberField extends AbstractField
{
    public function type(): string
    {
        return 'number';
    }

    protected function inputType(): string
    {
        return 'number';
    }

    public function sanitize($raw, array $field)
    {
        $raw = trim(wp_unslash((string) $raw));

        if ($raw === '') {
            return '';
        }

        // Keep it a canonical numeric string; drop anything that is not a number.
        return is_numeric($raw) ? (string) ($raw + 0) : '';
    }

    public function validate($value, array $field): ?string
    {
        $error = parent::validate($value, $field);

        if ($error !== null) {
            return $error;
        }

        if ($value === '') {
            return null;
        }

        $rules = isset($field['validation']) && is_array($field['validation']) ? $field['validation'] : [];
        $number = (float) $value;

        if (isset($rules['min']) && $rules['min'] !== '' && $number < (float) $rules['min']) {
            /* translators: %s: minimum value */
            return sprintf(__('Value must be at least %s.', 'softminal-b2b-wholesale-for-woocommerce'), $rules['min']);
        }

        if (isset($rules['max']) && $rules['max'] !== '' && $number > (float) $rules['max']) {
            /* translators: %s: maximum value */
            return sprintf(__('Value must be at most %s.', 'softminal-b2b-wholesale-for-woocommerce'), $rules['max']);
        }

        return null;
    }
}
