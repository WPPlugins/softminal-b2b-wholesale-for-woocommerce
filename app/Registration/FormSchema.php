<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\RegistrationForm;
use SoftminalB2B\Registration\Fields\FieldTypeRegistry;

/**
 * Works with a saved form schema: normalizes untrusted input into the canonical
 * shape, validates it, and — crucially for backward compatibility — flattens the
 * default form into the legacy `[key => [label, required, type]]` map that
 * {@see \SoftminalB2B\Registration\Applicant::fields()} and its
 * `smb2b_registration_fields` filter have always spoken. Existing consumers
 * (the storefront view, Registrations.vue) keep working unchanged; the full
 * schema is only read by the new renderer/builder.
 */
class FormSchema
{
    /**
     * Keys that map to native WordPress user fields rather than the business
     * meta bag — they are handled by the core part of the form, so they are
     * excluded from the flattened business-fields map.
     */
    public const RESERVED_KEYS = ['user_email', 'user_pass', 'first_name', 'last_name'];

    /**
     * The account fields every form must carry — they create the WP user, so
     * they are locked (never deletable) but fully layout-customizable in the
     * builder. Two rows: name (2-col) + email.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function accountRows(): array
    {
        return [
            [
                'id'      => 'row_account_name',
                'columns' => 2,
                'fields'  => [
                    ['id' => 'field_first_name', 'type' => 'text', 'key' => 'first_name', 'label' => __('First name', 'softminal-b2b-wholesale-for-woocommerce'), 'required' => true],
                    ['id' => 'field_last_name', 'type' => 'text', 'key' => 'last_name', 'label' => __('Last name', 'softminal-b2b-wholesale-for-woocommerce'), 'required' => false],
                ],
            ],
            [
                'id'      => 'row_account_email',
                'columns' => 1,
                'fields'  => [
                    ['id' => 'field_user_email', 'type' => 'email', 'key' => 'user_email', 'label' => __('Work email', 'softminal-b2b-wholesale-for-woocommerce'), 'required' => true, 'locked' => true, 'help' => __('We will send your account details here once approved.', 'softminal-b2b-wholesale-for-woocommerce')],
                ],
            ],
        ];
    }

    /** Does this schema already contain the (mandatory) email account field? */
    public static function hasAccountFields(array $schema): bool
    {
        return self::findField($schema, 'user_email') !== null;
    }

    /**
     * Find a field by key across all rows, or null.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    public static function findField(array $schema, string $key): ?array
    {
        foreach (self::fieldsOf($schema) as $field) {
            if (($field['key'] ?? '') === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Guarantee the account fields are present — prepended when missing, so
     * forms saved before the fields joined the schema still render + validate
     * correctly without a migration.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function ensureAccountFields(array $schema): array
    {
        if (self::hasAccountFields($schema)) {
            return $schema;
        }

        $rows = isset($schema['rows']) && is_array($schema['rows']) ? $schema['rows'] : [];

        // A form saved before the account fields existed often has its own
        // "Email" and "Name" fields. Adopt those as the account fields instead
        // of prepending a second email and name, which asked applicants for the
        // same thing twice. Mirrored in the builder's useFormSchema.js.
        $adoptedEmail = false;
        $hasFirstName = self::findField($schema, 'first_name') !== null;

        foreach ($rows as $r => $row) {
            foreach ((array) ($row['fields'] ?? []) as $f => $field) {
                if (!$adoptedEmail && ($field['type'] ?? '') === 'email') {
                    $rows[$r]['fields'][$f]['key']      = 'user_email';
                    $rows[$r]['fields'][$f]['required'] = true;
                    $rows[$r]['fields'][$f]['locked']   = true;
                    $adoptedEmail = true;
                } elseif (!$hasFirstName && ($field['type'] ?? '') === 'text' && self::isNameField($field)) {
                    $rows[$r]['fields'][$f]['key']      = 'first_name';
                    $rows[$r]['fields'][$f]['required'] = true;
                    $hasFirstName = true;
                }
            }
        }

        $prepend = [];
        foreach (self::accountRows() as $accountRow) {
            if ($accountRow['id'] === 'row_account_name' && $hasFirstName) {
                continue;
            }
            if ($accountRow['id'] === 'row_account_email' && $adoptedEmail) {
                continue;
            }
            $prepend[] = $accountRow;
        }

        $schema['rows'] = array_merge($prepend, $rows);

        return $schema;
    }

    /**
     * A single free-text "Name" / "Full name" / "Your name" field.
     *
     * @param array<string, mixed> $field
     */
    private static function isNameField(array $field): bool
    {
        $key   = strtolower((string) ($field['key'] ?? ''));
        $label = strtolower(trim((string) ($field['label'] ?? '')));

        return in_array($key, ['name', 'full_name', 'fullname', 'your_name'], true)
            || (bool) preg_match('/^(full |your |contact )?name$/', $label);
    }

    private static bool $booted = false;

    /**
     * Feed the saved default form through the reserved registration-fields seam,
     * so the whole plugin sees builder fields with no other code change.
     */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        add_filter('smb2b_registration_fields', [self::class, 'injectDefaultFields']);
    }

    /**
     * @param array<string, array{label:string, required:bool, type:string}> $fields
     * @return array<string, array{label:string, required:bool, type:string}>
     */
    public static function injectDefaultFields($fields): array
    {
        $form = self::safeDefaultForm();

        if ($form === null) {
            return is_array($fields) ? $fields : [];
        }

        $flattened = self::flatten((array) $form->form_schema);

        // If the saved form somehow yields nothing usable, keep the hardcoded
        // defaults so registration is never left field-less.
        return $flattened === [] ? (is_array($fields) ? $fields : []) : $flattened;
    }

    /**
     * Flatten a schema's input fields to the legacy map. Presentational fields
     * (heading/divider/…) and reserved WP-user keys are skipped; types the
     * legacy renderer can't draw are down-mapped to text/textarea so the current
     * storefront keeps rendering until Phase 4 upgrades it.
     *
     * @param array<string, mixed> $schema
     * @return array<string, array{label:string, required:bool, type:string}>
     */
    public static function flatten(array $schema): array
    {
        $out = [];

        foreach (self::fieldsOf($schema) as $field) {
            $type = (string) ($field['type'] ?? '');
            $key = (string) ($field['key'] ?? '');
            $handler = FieldTypeRegistry::get($type);

            if ($key === '' || $handler === null || !$handler->isInput()) {
                continue;
            }

            if (in_array($key, self::RESERVED_KEYS, true)) {
                continue;
            }

            $out[$key] = [
                'label'    => (string) ($field['label'] ?? $key),
                'required' => !empty($field['required']),
                'type'     => self::legacyType($type),
            ];
        }

        return $out;
    }

    /**
     * Iterate every field across every row, in order.
     *
     * @param array<string, mixed> $schema
     * @return array<int, array<string, mixed>>
     */
    public static function fieldsOf(array $schema): array
    {
        $rows = isset($schema['rows']) && is_array($schema['rows']) ? $schema['rows'] : [];
        $fields = [];

        foreach ($rows as $row) {
            $rowFields = is_array($row) && isset($row['fields']) && is_array($row['fields']) ? $row['fields'] : [];

            foreach ($rowFields as $field) {
                if (is_array($field)) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * Coerce untrusted input into the canonical schema shape: known types only,
     * sanitized keys/labels, columns clamped to 1–3, whitelisted conditional
     * operators. Anything unrecognized is dropped rather than trusted.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $rows = isset($schema['rows']) && is_array($schema['rows']) ? $schema['rows'] : [];
        $normalizedRows = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $columns = isset($row['columns']) ? (int) $row['columns'] : 1;
            $columns = max(1, min(3, $columns));

            $fields = isset($row['fields']) && is_array($row['fields']) ? $row['fields'] : [];
            $normalizedFields = [];

            foreach ($fields as $field) {
                $normalized = self::normalizeField($field);

                if ($normalized !== null) {
                    $normalizedFields[] = $normalized;
                }
            }

            $normalizedRows[] = [
                'id'      => sanitize_key((string) ($row['id'] ?? uniqid('row_', false))),
                'columns' => $columns,
                'fields'  => $normalizedFields,
            ];
        }

        return [
            'version'  => RegistrationForm::SCHEMA_VERSION,
            'settings' => self::normalizeSettings($schema['settings'] ?? []),
            'rows'     => $normalizedRows,
        ];
    }

    /**
     * Structural validation. Returns a list of human-readable errors; an empty
     * list means the schema is acceptable.
     *
     * @param array<string, mixed> $schema
     * @return string[]
     */
    public static function validate(array $schema): array
    {
        $errors = [];
        $fields = self::fieldsOf($schema);
        $seenKeys = [];

        foreach ($fields as $field) {
            $type = (string) ($field['type'] ?? '');

            if (!FieldTypeRegistry::has($type)) {
                /* translators: %s: field type token */
                $errors[] = sprintf(__('Unknown field type: %s', 'softminal-b2b-wholesale-for-woocommerce'), $type);
                continue;
            }

            $handler = FieldTypeRegistry::get($type);

            if ($handler !== null && $handler->isInput()) {
                $key = (string) ($field['key'] ?? '');

                if ($key === '') {
                    $errors[] = __('Every input field needs a key.', 'softminal-b2b-wholesale-for-woocommerce');
                } elseif (isset($seenKeys[$key])) {
                    /* translators: %s: field key */
                    $errors[] = sprintf(__('Duplicate field key: %s', 'softminal-b2b-wholesale-for-woocommerce'), $key);
                } else {
                    $seenKeys[$key] = true;
                }
            }

            foreach (self::conditionalRules($field) as $rule) {
                $op = (string) ($rule['op'] ?? '');

                if ($op !== '' && !in_array($op, ConditionalEvaluator::operators(), true)) {
                    /* translators: %s: operator token */
                    $errors[] = sprintf(__('Unknown conditional operator: %s', 'softminal-b2b-wholesale-for-woocommerce'), $op);
                }
            }
        }

        return $errors;
    }

    /**
     * @param mixed $field
     * @return array<string, mixed>|null
     */
    private static function normalizeField($field): ?array
    {
        if (!is_array($field)) {
            return null;
        }

        $type = (string) ($field['type'] ?? '');

        if (!FieldTypeRegistry::has($type)) {
            return null; // drop unknown types rather than trust them
        }

        $out = [
            'id'          => sanitize_key((string) ($field['id'] ?? uniqid('field_', false))),
            'type'        => $type,
            'key'         => sanitize_key((string) ($field['key'] ?? '')),
            'label'       => sanitize_text_field((string) ($field['label'] ?? '')),
            'required'    => !empty($field['required']),
            'placeholder' => sanitize_text_field((string) ($field['placeholder'] ?? '')),
            'help'        => sanitize_text_field((string) ($field['help'] ?? '')),
        ];

        // Locked = an always-included account field (first_name / last_name /
        // user_email). Layout-customizable but never deletable.
        if (!empty($field['locked'])) {
            $out['locked'] = true;
        }

        // Optional per-field label-position override ('' / unset = inherit the
        // form default).
        $pos = (string) ($field['labelPosition'] ?? '');
        if (in_array($pos, ['top', 'left', 'hidden'], true)) {
            $out['labelPosition'] = $pos;
        }

        if (isset($field['options']) && is_array($field['options'])) {
            $out['options'] = self::normalizeOptions($field['options']);
        }

        if (isset($field['validation']) && is_array($field['validation'])) {
            $out['validation'] = array_map('sanitize_text_field', array_map('strval', $field['validation']));
        }

        if (isset($field['file']) && is_array($field['file'])) {
            $out['file'] = self::normalizeFileRules($field['file']);
        }

        if (isset($field['map']) && is_array($field['map'])) {
            $out['map'] = array_map('sanitize_text_field', array_map('strval', $field['map']));
        }

        if (isset($field['conditional']) && is_array($field['conditional'])) {
            $out['conditional'] = self::normalizeConditional($field['conditional']);
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $options
     * @return array<int, array{label:string, value:string}>
     */
    private static function normalizeOptions(array $options): array
    {
        $out = [];

        foreach ($options as $option) {
            if (is_array($option)) {
                $value = sanitize_text_field((string) ($option['value'] ?? ''));
                $label = sanitize_text_field((string) ($option['label'] ?? $value));
            } elseif (is_scalar($option)) {
                $value = sanitize_text_field((string) $option);
                $label = $value;
            } else {
                continue;
            }

            if ($value !== '') {
                $out[] = ['label' => $label, 'value' => $value];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private static function normalizeFileRules(array $file): array
    {
        $types = isset($file['types']) && is_array($file['types'])
            ? array_values(array_filter(array_map('sanitize_key', array_map('strval', $file['types']))))
            : [];

        return [
            'types'    => $types,
            'maxSize'  => isset($file['maxSize']) ? max(0, (int) $file['maxSize']) : 5,
            'private'  => !isset($file['private']) || !empty($file['private']),
            'multiple' => !empty($file['multiple']),
        ];
    }

    /**
     * @param array<string, mixed> $conditional
     * @return array<string, mixed>
     */
    private static function normalizeConditional(array $conditional): array
    {
        $rules = [];

        foreach (($conditional['rules'] ?? []) as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $op = (string) ($rule['op'] ?? ConditionalEvaluator::OP_IS);

            if (!in_array($op, ConditionalEvaluator::operators(), true)) {
                continue; // silently drop rules with an unknown operator
            }

            $rules[] = [
                'field' => sanitize_key((string) ($rule['field'] ?? '')),
                'op'    => $op,
                'value' => sanitize_text_field((string) ($rule['value'] ?? '')),
            ];
        }

        return [
            'enabled' => !empty($conditional['enabled']),
            'action'  => ($conditional['action'] ?? 'show') === 'hide' ? 'hide' : 'show',
            'match'   => ($conditional['match'] ?? 'all') === 'any' ? 'any' : 'all',
            'rules'   => $rules,
        ];
    }

    /**
     * @param mixed $settings
     * @return array<string, mixed>
     */
    private static function normalizeSettings($settings): array
    {
        $settings = is_array($settings) ? $settings : [];
        $spam = isset($settings['spam']) && is_array($settings['spam']) ? $settings['spam'] : [];

        $captcha = (string) ($spam['captcha'] ?? 'none');
        if (!in_array($captcha, ['none', 'recaptcha', 'turnstile'], true)) {
            $captcha = 'none';
        }

        $align = (string) ($settings['submitAlign'] ?? 'left');
        if (!in_array($align, ['left', 'center', 'right', 'full'], true)) {
            $align = 'left';
        }

        $labelPosition = (string) ($settings['labelPosition'] ?? 'top');
        if (!in_array($labelPosition, ['top', 'left', 'hidden'], true)) {
            $labelPosition = 'top';
        }

        return [
            'submitLabel'    => sanitize_text_field((string) ($settings['submitLabel'] ?? __('Create account', 'softminal-b2b-wholesale-for-woocommerce'))),
            'successMessage' => sanitize_text_field((string) ($settings['successMessage'] ?? '')),
            'submitAlign'    => $align,
            'labelPosition'  => $labelPosition,
            'spam'           => [
                'honeypot'       => !isset($spam['honeypot']) || !empty($spam['honeypot']),
                'minFillSeconds' => isset($spam['minFillSeconds']) ? max(0, (int) $spam['minFillSeconds']) : 3,
                'captcha'        => $captcha,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $field
     * @return array<int, array<string, mixed>>
     */
    private static function conditionalRules(array $field): array
    {
        $conditional = isset($field['conditional']) && is_array($field['conditional']) ? $field['conditional'] : [];
        $rules = isset($conditional['rules']) && is_array($conditional['rules']) ? $conditional['rules'] : [];

        return array_values(array_filter($rules, 'is_array'));
    }

    private static function legacyType(string $type): string
    {
        if ($type === 'textarea') {
            return 'textarea';
        }

        if ($type === 'tel') {
            return 'tel';
        }

        // Everything else the legacy storefront renderer can only draw as text.
        return 'text';
    }

    private static function safeDefaultForm(): ?RegistrationForm
    {
        try {
            return RegistrationForm::defaultForm();
        } catch (\Throwable $e) {
            // Table missing mid-upgrade, etc. — fall back to hardcoded defaults.
            return null;
        }
    }
}
