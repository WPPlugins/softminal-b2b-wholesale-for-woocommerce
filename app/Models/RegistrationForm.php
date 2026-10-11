<?php

namespace SoftminalB2B\Models;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A saved B2B registration form (the form builder, FEATURES C1).
 *
 * A store may have several forms — a default one plus role/group-specific ones,
 * a WholesaleX free feature — so forms get their own table rather than a single
 * option. The whole field layout lives in one JSON document (`form_schema`);
 * submitted *values* stay in user meta (`smb2b_business`), extending today's
 * Applicant approach rather than replacing it.
 *
 * Note: the column is `form_schema`, not `schema` — `SCHEMA` is a reserved MySQL
 * keyword and dbDelta does not backtick column names.
 *
 * @property int|null    $id
 * @property string      $title
 * @property string      $slug
 * @property array       $form_schema  version + settings + rows[] of fields[]
 * @property string|null $role_key     optional role this form targets
 * @property int|null    $group_id     optional group this form targets
 * @property bool        $is_default   the form used by the bare shortcode/block
 * @property bool        $active
 * @property string      $created_at
 * @property string      $updated_at
 */
class RegistrationForm extends Model
{
    protected $table = 'registration_forms';
    protected $timestamps = true;

    protected $fillable = [
        'title',
        'slug',
        'form_schema',
        'role_key',
        'group_id',
        'is_default',
        'active',
    ];

    protected $casts = [
        'form_schema' => 'json',
        'is_default'  => 'boolean',
        'active'      => 'boolean',
    ];

    public const SCHEMA_VERSION = 1;

    /**
     * The active default form — the one the bare `[smb2b_registration]`
     * shortcode and block render. Returns null before the seed has run.
     */
    public static function defaultForm(): ?self
    {
        return self::where('is_default', 1)
            ->andWhere('active', 1)
            ->first();
    }

    /**
     * A URL-safe slug unique across forms, deriving from the title and
     * appending -2, -3, … on collision. Mirrors Group::uniqueSlug.
     */
    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = sanitize_title($title);

        if ($base === '') {
            $base = 'form';
        }

        $slug = $base;
        $suffix = 2;

        while (true) {
            $existing = static::where('slug', $slug)->first();

            if (!$existing || ($ignoreId !== null && (int) $existing->id === $ignoreId)) {
                return $slug;
            }

            $slug = $base . '-' . $suffix;
            $suffix++;
        }
    }

    /**
     * Make one form the (single) default, clearing the flag on every other form
     * so the "which form does the bare shortcode render" question always has one
     * answer. Also activates the chosen form — a hidden default would be useless.
     */
    public static function setDefault(int $id): void
    {
        foreach (static::where('is_default', 1)->get() as $form) {
            if ((int) $form->id !== $id) {
                static::update((int) $form->id, ['is_default' => false]);
            }
        }

        static::update($id, ['is_default' => true, 'active' => true]);
    }

    /**
     * The seed schema: the four business fields the plugin has always shipped,
     * so an upgraded install reproduces today's form exactly (regression-safe).
     * Types match the legacy renderer (text / tel / textarea).
     *
     * @return array<string, mixed>
     */
    public static function defaultSchema(): array
    {
        return [
            'version'  => self::SCHEMA_VERSION,
            'settings' => [
                'submitLabel'    => __('Create account', 'softminal-b2b-wholesale-for-woocommerce'),
                'successMessage' => __('Thanks! Your application is being reviewed.', 'softminal-b2b-wholesale-for-woocommerce'),
                'spam'           => [
                    'honeypot'       => true,
                    'minFillSeconds' => 3,
                    'captcha'        => 'none',
                ],
            ],
            'rows' => array_merge(
                \SoftminalB2B\Registration\FormSchema::accountRows(),
                [
                    self::row('company_name', 'text', __('Company name', 'softminal-b2b-wholesale-for-woocommerce'), true),
                    self::row('vat_number', 'text', __('VAT or tax ID', 'softminal-b2b-wholesale-for-woocommerce'), false),
                    self::row('phone', 'tel', __('Phone', 'softminal-b2b-wholesale-for-woocommerce'), true),
                    self::row('address', 'textarea', __('Business address', 'softminal-b2b-wholesale-for-woocommerce'), false),
                ]
            ),
        ];
    }

    /**
     * A single-column row holding one field — the shape the builder produces.
     *
     * @return array<string, mixed>
     */
    private static function row(string $key, string $type, string $label, bool $required): array
    {
        return [
            'id'      => 'row_' . $key,
            'columns' => 1,
            'fields'  => [
                [
                    'id'       => 'field_' . $key,
                    'type'     => $type,
                    'key'      => $key,
                    'label'    => $label,
                    'required' => $required,
                ],
            ],
        ];
    }
}
