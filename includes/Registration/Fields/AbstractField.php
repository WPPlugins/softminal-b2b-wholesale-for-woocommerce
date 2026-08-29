<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared behaviour for every field type: the common required check, the label
 * plumbing, and a generic `<input>` renderer. Concrete handlers stay a few
 * lines — they override only what makes their type different.
 */
abstract class AbstractField implements FieldTypeInterface
{
    /** HTML input `type` for the generic renderer. Override for non-text inputs. */
    protected function inputType(): string
    {
        return 'text';
    }

    /**
     * True for presentational types (heading, divider, …) that carry no value.
     * They never sanitize, validate or flatten into the business-fields map.
     */
    public function isInput(): bool
    {
        return true;
    }

    public function defaults(): array
    {
        return [];
    }

    /**
     * @param mixed                $raw
     * @param array<string, mixed> $field
     * @return mixed
     */
    public function sanitize($raw, array $field)
    {
        return sanitize_text_field(wp_unslash((string) $raw));
    }

    /**
     * @param mixed                $value
     * @param array<string, mixed> $field
     */
    public function validate($value, array $field): ?string
    {
        if ($this->isRequired($field) && $this->isEmptyValue($value)) {
            return $this->requiredError($field);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $field
     * @param mixed                $value
     */
    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);

        return sprintf(
            '<input type="%s" name="%s" id="%s" value="%s"%s%s%s />',
            esc_attr($this->inputType()),
            esc_attr($name),
            esc_attr($name),
            esc_attr(is_scalar($value) ? (string) $value : ''),
            $this->requiredAttr($field),
            $this->placeholderAttr($field),
            $this->describedByAttr($field)
        );
    }

    /** ` required aria-required="true"` for a required field, else ''. */
    protected function requiredAttr(array $field): string
    {
        return $this->isRequired($field) ? ' required aria-required="true"' : '';
    }

    /** Associate a field's help text with its control for screen readers. */
    protected function describedByAttr(array $field): string
    {
        $help = isset($field['help']) ? (string) $field['help'] : '';

        if ($help === '') {
            return '';
        }

        return ' aria-describedby="' . esc_attr($this->inputName($field)) . '_help"';
    }

    /** @param array<string, mixed> $field */
    protected function isRequired(array $field): bool
    {
        return !empty($field['required']);
    }

    /** @param mixed $value */
    protected function isEmptyValue($value): bool
    {
        return $value === '' || $value === null || $value === [] || $value === false;
    }

    /** @param array<string, mixed> $field */
    protected function inputName(array $field): string
    {
        $key = isset($field['key']) ? (string) $field['key'] : '';

        return 'smb2b_' . $key;
    }

    /** @param array<string, mixed> $field */
    protected function placeholderAttr(array $field): string
    {
        $placeholder = isset($field['placeholder']) ? (string) $field['placeholder'] : '';

        return $placeholder === '' ? '' : ' placeholder="' . esc_attr($placeholder) . '"';
    }

    /** @param array<string, mixed> $field */
    protected function requiredError(array $field): string
    {
        $label = isset($field['label']) && $field['label'] !== ''
            ? (string) $field['label']
            : __('this field', 'softminal-b2b-wholesale-for-woocommerce');

        /* translators: %s: field label */
        return sprintf(__('Please enter your %s.', 'softminal-b2b-wholesale-for-woocommerce'), strtolower($label));
    }
}
