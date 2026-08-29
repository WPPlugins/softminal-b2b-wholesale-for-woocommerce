<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared base for the option-backed types (select, radio, checkbox). Holds the
 * option plumbing — reading the configured `options`, and constraining a
 * submitted value to the allowed set so nothing off-list is ever stored.
 */
abstract class ChoiceField extends AbstractField
{
    public function defaults(): array
    {
        return [
            'options' => [
                ['label' => __('Option 1', 'softminal-b2b-wholesale-for-woocommerce'), 'value' => 'option_1'],
                ['label' => __('Option 2', 'softminal-b2b-wholesale-for-woocommerce'), 'value' => 'option_2'],
            ],
        ];
    }

    /**
     * The values the field offers, normalized to a flat list of strings.
     *
     * @param array<string, mixed> $field
     * @return string[]
     */
    protected function allowedValues(array $field): array
    {
        $options = isset($field['options']) && is_array($field['options']) ? $field['options'] : [];
        $values = [];

        foreach ($options as $option) {
            if (is_array($option) && isset($option['value'])) {
                $values[] = (string) $option['value'];
            } elseif (is_scalar($option)) {
                $values[] = (string) $option;
            }
        }

        return $values;
    }

    /**
     * Constrain a single submitted value to the allowed set; unknown → ''.
     *
     * @param mixed                $raw
     * @param array<string, mixed> $field
     */
    public function sanitize($raw, array $field)
    {
        $value = sanitize_text_field(wp_unslash((string) $raw));

        return in_array($value, $this->allowedValues($field), true) ? $value : '';
    }

    /**
     * Options as label/value pairs for rendering. A bare string option becomes
     * its own label and value; a missing label falls back to the value.
     *
     * @param array<string, mixed> $field
     * @return array<int, array{label:string, value:string}>
     */
    protected function optionPairs(array $field): array
    {
        $options = isset($field['options']) && is_array($field['options']) ? $field['options'] : [];
        $pairs = [];

        foreach ($options as $option) {
            if (is_array($option) && isset($option['value'])) {
                $value = (string) $option['value'];
                $label = isset($option['label']) && $option['label'] !== '' ? (string) $option['label'] : $value;
                $pairs[] = ['label' => $label, 'value' => $value];
            } elseif (is_scalar($option)) {
                $pairs[] = ['label' => (string) $option, 'value' => (string) $option];
            }
        }

        return $pairs;
    }
}
