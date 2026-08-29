<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The single dispatch point for field types. The renderer, sanitizer and
 * validator all resolve a handler here rather than switching on a type string,
 * so a new type is one handler class + one line in {@see self::core()} (or a
 * third-party addition via the `smb2b_registration_field_types` filter). This
 * PHP registry is the mirror of the JS `fieldTypes.js` registry (Phase 3).
 */
class FieldTypeRegistry
{
    /** @var array<string, FieldTypeInterface>|null */
    private static ?array $handlers = null;

    /**
     * @return array<string, FieldTypeInterface> keyed by type token
     */
    public static function all(): array
    {
        if (self::$handlers === null) {
            $handlers = [];

            foreach (self::core() as $handler) {
                $handlers[$handler->type()] = $handler;
            }

            /**
             * Register additional registration field types.
             *
             * @param array<string, FieldTypeInterface> $handlers type => handler
             */
            $filtered = apply_filters('smb2b_registration_field_types', $handlers);

            // Keep only real handlers so a bad filter return can't poison dispatch.
            self::$handlers = array_filter(
                is_array($filtered) ? $filtered : $handlers,
                static function ($handler) {
                    return $handler instanceof FieldTypeInterface;
                }
            );
        }

        return self::$handlers;
    }

    public static function get(string $type): ?FieldTypeInterface
    {
        return self::all()[$type] ?? null;
    }

    public static function has(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    /**
     * @return string[]
     */
    public static function types(): array
    {
        return array_keys(self::all());
    }

    /** Test seam: drop the memoized set so a filter added mid-request is seen. */
    public static function flush(): void
    {
        self::$handlers = null;
    }

    /**
     * The types core ships. Adding one here (plus its handler class) is the only
     * change needed for a new built-in field type.
     *
     * @return FieldTypeInterface[]
     */
    private static function core(): array
    {
        return [
            new TextField(),
            new EmailField(),
            new TelField(),
            new UrlField(),
            new NumberField(),
            new DateField(),
            new TextareaField(),
            new PasswordField(),
            new SelectField(),
            new RadioField(),
            new CheckboxField(),
            new FileField(),
            new VatField(),
            new RoleGroupField(),
            new HeadingField(),
            new ParagraphField(),
            new DividerField(),
            new ConsentField(),
        ];
    }
}
