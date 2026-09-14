<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A block of explanatory text — layout only, no value. */
class ParagraphField extends PresentationalField
{
    public function type(): string
    {
        return 'paragraph';
    }

    public function render(array $field, $value = ''): string
    {
        $text = isset($field['help']) && $field['help'] !== ''
            ? (string) $field['help']
            : (isset($field['label']) ? (string) $field['label'] : '');

        return '<p class="smb2b-register__paragraph">' . wp_kses_post($text) . '</p>';
    }
}
