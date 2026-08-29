<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A file upload (resale certificates, tax docs, …). Phase 1 defines the type,
 * its config defaults, and the required check only — the actual protected-dir
 * upload, MIME/size enforcement and gated download land in Phase 4/6, which is
 * why sanitize() here returns the raw attachment id(s) untouched and the upload
 * seam is marked below.
 *
 * @see docs/FORM_BUILDER_PLAN.md Phase 4 — protected file storage
 */
class FileField extends AbstractField
{
    public function type(): string
    {
        return 'file';
    }

    public function defaults(): array
    {
        return [
            'file' => [
                'types'    => ['pdf', 'jpg', 'jpeg', 'png'],
                'maxSize'  => 5, // megabytes
                'private'  => true,
                'multiple' => false,
            ],
        ];
    }

    /**
     * Phase 1: values arrive as attachment id(s) once Phase 4 wires the upload;
     * we only coerce to a clean int / int[] here. The move-to-protected-dir and
     * MIME/size checks belong to the upload seam (Phase 4), not to sanitize().
     *
     * @param mixed                $raw
     * @param array<string, mixed> $field
     * @return int|int[]
     */
    public function sanitize($raw, array $field)
    {
        $multiple = !empty($field['file']['multiple']);

        if ($multiple) {
            return array_values(array_filter(array_map('absint', (array) $raw)));
        }

        return absint(is_array($raw) ? reset($raw) : $raw);
    }

    public function validate($value, array $field): ?string
    {
        if ($this->isRequired($field) && empty($value)) {
            $label = isset($field['label']) && $field['label'] !== ''
                ? (string) $field['label']
                : __('a file', 'softminal-b2b-wholesale-for-woocommerce');

            /* translators: %s: field label */
            return sprintf(__('Please upload %s.', 'softminal-b2b-wholesale-for-woocommerce'), strtolower($label));
        }

        return null;
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);
        $multiple = !empty($field['file']['multiple']);

        return sprintf(
            '<input type="file" name="%s%s" id="%s"%s%s />',
            esc_attr($name),
            $multiple ? '[]' : '',
            esc_attr($name),
            $multiple ? ' multiple' : '',
            $this->isRequired($field) ? ' required' : ''
        );
    }
}
