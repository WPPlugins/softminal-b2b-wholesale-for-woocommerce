<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A single opt-in checkbox (terms / GDPR consent). Stored as '1' when ticked,
 * '' otherwise. When required (the usual case) the applicant must tick it.
 */
class ConsentField extends AbstractField
{
    public function type(): string
    {
        return 'consent';
    }

    public function defaults(): array
    {
        return [
            'required' => true,
            'label'    => __('I agree to the terms', 'softminal-b2b-wholesale-for-woocommerce'),
        ];
    }

    public function sanitize($raw, array $field)
    {
        return empty($raw) ? '' : '1';
    }

    public function validate($value, array $field): ?string
    {
        if ($this->isRequired($field) && $value !== '1') {
            return __('Please confirm you agree before continuing.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);
        $label = isset($field['label']) ? (string) $field['label'] : '';

        return sprintf(
            '<label class="smb2b-register__consent"><input type="checkbox" name="%s" id="%s" value="1"%s%s /> %s</label>',
            esc_attr($name),
            esc_attr($name),
            checked((string) $value, '1', false),
            $this->isRequired($field) ? ' required' : '',
            wp_kses_post($label)
        );
    }
}
