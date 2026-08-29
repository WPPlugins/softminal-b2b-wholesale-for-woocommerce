<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A single-choice dropdown. */
class SelectField extends ChoiceField
{
    public function type(): string
    {
        return 'select';
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);
        $value = is_scalar($value) ? (string) $value : '';

        $options = '<option value="">' . esc_html($this->placeholder($field)) . '</option>';

        foreach ($this->optionPairs($field) as $pair) {
            $options .= sprintf(
                '<option value="%s"%s>%s</option>',
                esc_attr($pair['value']),
                selected($value, $pair['value'], false),
                esc_html($pair['label'])
            );
        }

        return sprintf(
            '<select name="%s" id="%s"%s%s>%s</select>',
            esc_attr($name),
            esc_attr($name),
            $this->requiredAttr($field),
            $this->describedByAttr($field),
            $options
        );
    }

    /** @param array<string, mixed> $field */
    private function placeholder(array $field): string
    {
        $placeholder = isset($field['placeholder']) ? (string) $field['placeholder'] : '';

        return $placeholder !== '' ? $placeholder : __('Choose…', 'softminal-b2b-wholesale-for-woocommerce');
    }
}
