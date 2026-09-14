<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A multi-select checkbox group. The stored value is an array of chosen values. */
class CheckboxField extends ChoiceField
{
    public function type(): string
    {
        return 'checkbox';
    }

    /**
     * @param mixed                $raw
     * @param array<string, mixed> $field
     * @return string[]
     */
    public function sanitize($raw, array $field)
    {
        $raw = wp_unslash($raw);
        $allowed = $this->allowedValues($field);
        $selected = [];

        foreach ((array) $raw as $value) {
            $value = sanitize_text_field((string) $value);

            if (in_array($value, $allowed, true) && !in_array($value, $selected, true)) {
                $selected[] = $value;
            }
        }

        return $selected;
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field) . '[]';
        $chosen = is_array($value) ? array_map('strval', $value) : [];
        $out = '';

        foreach ($this->optionPairs($field) as $i => $pair) {
            $id = $this->inputName($field) . '_' . $i;
            $out .= sprintf(
                '<label class="smb2b-register__choice"><input type="checkbox" name="%s" id="%s" value="%s"%s /> %s</label>',
                esc_attr($name),
                esc_attr($id),
                esc_attr($pair['value']),
                in_array($pair['value'], $chosen, true) ? ' checked' : '',
                esc_html($pair['label'])
            );
        }

        return $out;
    }
}
