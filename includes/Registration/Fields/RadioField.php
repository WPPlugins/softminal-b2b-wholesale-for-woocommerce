<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A single-choice radio group. */
class RadioField extends ChoiceField
{
    public function type(): string
    {
        return 'radio';
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);
        $value = is_scalar($value) ? (string) $value : '';
        $out = '';

        foreach ($this->optionPairs($field) as $i => $pair) {
            $id = $name . '_' . $i;
            $out .= sprintf(
                '<label class="smb2b-register__choice"><input type="radio" name="%s" id="%s" value="%s"%s%s /> %s</label>',
                esc_attr($name),
                esc_attr($id),
                esc_attr($pair['value']),
                checked($value, $pair['value'], false),
                $this->isRequired($field) ? ' required' : '',
                esc_html($pair['label'])
            );
        }

        return $out;
    }
}
