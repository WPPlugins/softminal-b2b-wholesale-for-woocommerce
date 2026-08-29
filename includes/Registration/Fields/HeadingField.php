<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A section heading — layout only, no value. */
class HeadingField extends PresentationalField
{
    public function type(): string
    {
        return 'heading';
    }

    public function render(array $field, $value = ''): string
    {
        $label = isset($field['label']) ? (string) $field['label'] : '';

        return '<h3 class="smb2b-register__heading">' . esc_html($label) . '</h3>';
    }
}
