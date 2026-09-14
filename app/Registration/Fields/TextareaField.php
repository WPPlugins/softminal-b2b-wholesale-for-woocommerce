<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** Multi-line free text. */
class TextareaField extends AbstractField
{
    public function type(): string
    {
        return 'textarea';
    }

    public function sanitize($raw, array $field)
    {
        return sanitize_textarea_field(wp_unslash((string) $raw));
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);

        return sprintf(
            '<textarea name="%s" id="%s" rows="3"%s%s%s>%s</textarea>',
            esc_attr($name),
            esc_attr($name),
            $this->requiredAttr($field),
            $this->placeholderAttr($field),
            $this->describedByAttr($field),
            esc_textarea(is_scalar($value) ? (string) $value : '')
        );
    }
}
