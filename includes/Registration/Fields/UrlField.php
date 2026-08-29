<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A web address, stored via esc_url_raw. */
class UrlField extends AbstractField
{
    public function type(): string
    {
        return 'url';
    }

    protected function inputType(): string
    {
        return 'url';
    }

    public function sanitize($raw, array $field)
    {
        return esc_url_raw(trim(wp_unslash((string) $raw)));
    }

    public function validate($value, array $field): ?string
    {
        $error = parent::validate($value, $field);

        if ($error !== null) {
            return $error;
        }

        if ($value !== '' && !wp_http_validate_url($value)) {
            return __('Please enter a valid URL.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }
}
