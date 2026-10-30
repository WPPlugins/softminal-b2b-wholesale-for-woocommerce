<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared JSON-Schema fragments, so every ability describes pagination, ids
 * and the rest the same way.
 */
class Schema
{
    public const MAX_PER_PAGE = 50;

    /**
     * For an ability that takes nothing. The `default` lets core normalise a
     * missing input to an empty object, which is what MCP clients send.
     *
     * @return array<string, mixed>
     */
    public static function noInput(): array
    {
        return [
            'type'                 => 'object',
            'default'              => [],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function paginationInput(): array
    {
        return [
            'page'     => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'default' => 20],
        ];
    }

    /**
     * An object input with the given properties; `default` lets core
     * normalise a missing input to an empty object.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param array<int, string>                  $required
     * @return array<string, mixed>
     */
    public static function input(array $properties, array $required = []): array
    {
        $schema = [
            'type'                 => 'object',
            'properties'           => $properties,
            'additionalProperties' => false,
        ];

        if ($required) {
            $schema['required'] = $required;
        } else {
            $schema['default'] = [];
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public static function id(string $description): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'description' => $description];
    }

    /**
     * `{ amount, formatted, currency }` — see Ability::money().
     *
     * @return array<string, mixed>
     */
    public static function money(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'amount'    => ['type' => 'number'],
                'formatted' => ['type' => 'string'],
                'currency'  => ['type' => 'string'],
            ],
        ];
    }

    /**
     * The `{ items, total, page, per_page }` envelope every list ability returns.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public static function listOutput(array $item): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'items'    => ['type' => 'array', 'items' => $item],
                'total'    => ['type' => 'integer'],
                'page'     => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ],
        ];
    }

    /**
     * Slice an already-loaded list into the list envelope.
     *
     * @param array<int, mixed>    $items
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function paginate(array $items, array $input): array
    {
        $page    = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($input['per_page'] ?? 20)));

        return [
            'items'    => array_values(array_slice($items, ($page - 1) * $perPage, $perPage)),
            'total'    => count($items),
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }
}
