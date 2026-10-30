<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\Resolver;

/**
 * What one price rule would do, before it exists: how many products it
 * reaches and a sample of before → after prices, through the Resolver's own
 * rule math. It answers "what does this rule do", deliberately ignoring the
 * store's other rules — "what will the shopper pay" is resolve-price.
 */
class Preview
{
    /**
     * @param array<string, mixed> $rule Attributes as PriceRule::validate() returns them.
     * @return array{affected_products: int|null, sample: array<int, array<string, mixed>>, summary: string}
     */
    public static function rule(array $rule): array
    {
        $limit    = max(1, (int) apply_filters('smb2b_ability_preview_sample', 25));
        $scope    = (string) $rule['scope'];
        $objectId = (int) ($rule['object_id'] ?? 0);
        $qty      = max(1, (int) ($rule['min_qty'] ?? 1));

        [$ids, $affected] = self::targets($scope, $objectId, $limit);

        $row    = $rule + ['id' => 0, 'priority' => 0, 'max_qty' => null];
        $sample = [];

        foreach ($ids as $id) {
            $product = wc_get_product($id);

            if (!$product) {
                continue;
            }

            $regular = (float) $product->get_regular_price();

            if ($regular <= 0) {
                continue;
            }

            $best  = Resolver::bestOfRules([$row], $qty, $regular);
            $after = $best ? (float) $best['price'] : $regular;

            $sample[] = [
                'id'        => (int) $id,
                'sku'       => (string) $product->get_sku(),
                'name'      => $product->get_name(),
                'regular'   => self::format($regular),
                'resolved'  => self::format($after),
            ];
        }

        return [
            'affected_products' => $affected,
            'sample'            => $sample,
            'summary'           => self::summary($affected, $sample[0] ?? null),
        ];
    }

    /**
     * @return array{0: array<int, int>, 1: int|null} Sample product ids, and the total reached (null = one customer's whole catalogue).
     */
    private static function targets(string $scope, int $objectId, int $limit): array
    {
        $query = ['status' => 'publish', 'limit' => $limit, 'return' => 'ids', 'type' => ['simple', 'variation', 'variable'], 'paginate' => true];

        switch ($scope) {
            case PriceRule::SCOPE_PRODUCT:
                return [[$objectId], 1];

            case PriceRule::SCOPE_CATEGORY:
            case PriceRule::SCOPE_TAG:
                $term = get_term($objectId);
                if (!$term || is_wp_error($term)) {
                    return [[], 0];
                }
                $query[$scope === PriceRule::SCOPE_CATEGORY ? 'category' : 'tag'] = [$term->slug];
                break;

            case PriceRule::SCOPE_GLOBAL:
            case PriceRule::SCOPE_CUSTOMER:
                break;

            default:
                return [[], 0];
        }

        $result = wc_get_products($query);

        return [array_map('intval', (array) $result->products), (int) $result->total];
    }

    /**
     * @return array{amount: float, formatted: string}
     */
    private static function format(float $amount): array
    {
        return [
            'amount'    => round($amount, wc_get_price_decimals()),
            'formatted' => html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8'),
        ];
    }

    /**
     * @param array<string, mixed>|null $example
     */
    private static function summary(?int $affected, ?array $example): string
    {
        $line = sprintf(
            /* translators: %d: number of products */
            _n('Would change the price of %d product', 'Would change the price of %d products', (int) $affected, 'softminal-b2b-wholesale-for-woocommerce'),
            (int) $affected
        );

        if ($example) {
            $line .= ' ' . sprintf(
                /* translators: 1: product name, 2: price before, 3: price after */
                __('(e.g. %1$s %2$s → %3$s)', 'softminal-b2b-wholesale-for-woocommerce'),
                $example['name'],
                $example['regular']['formatted'],
                $example['resolved']['formatted']
            );
        }

        return $line . '.';
    }
}
