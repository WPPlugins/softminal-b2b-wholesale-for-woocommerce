<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One field type = one handler. The renderer, sanitizer and validator all
 * dispatch through the {@see FieldTypeRegistry}, so adding a type is a single
 * class plus one registry entry — never a growing switch statement.
 *
 * A field's runtime config is the associative array persisted in the form
 * schema (see FormSchema): `['id','type','key','label','required','placeholder',
 * 'help','default','options','validation','file','map','conditional', ...]`.
 */
interface FieldTypeInterface
{
    /** The `type` token this handler answers to (e.g. `text`, `select`, `vat`). */
    public function type(): string;

    /**
     * False for presentational types (heading, paragraph, divider) that carry no
     * value: they are never sanitized or validated, and never flatten into the
     * business-fields map. Part of the contract because the renderer, the schema
     * and the submission handler all branch on it — including for a handler
     * added through the `smb2b_registration_field_types` filter.
     * {@see AbstractField} answers true, {@see PresentationalField} false.
     */
    public function isInput(): bool;

    /**
     * Config keys this type adds on top of the common ones, with sane defaults.
     * The builder seeds a new field of this type from here.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array;

    /**
     * Turn one field's raw request value into what we store. Handlers own their
     * own unslashing + sanitizing so the submission controller stays thin.
     *
     * @param mixed                $raw
     * @param array<string, mixed> $field
     * @return mixed
     */
    public function sanitize($raw, array $field);

    /**
     * Validate an already-sanitized value. Return a human-readable error string,
     * or null when the value is acceptable. Required-ness is enforced here too.
     *
     * @param mixed                $value
     * @param array<string, mixed> $field
     */
    public function validate($value, array $field): ?string;

    /**
     * Render the field's storefront HTML. Phase 1 ships minimal, correct markup;
     * Phase 4 expands it (layout, a11y, private uploads) — all through this seam.
     *
     * @param array<string, mixed> $field
     * @param mixed                $value
     */
    public function render(array $field, $value = ''): string;
}
