<?php

namespace SoftminalB2B\Models;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A cart-level discount (roadmap G3, DB 1.13.0): the more a B2B buyer's cart
 * holds — by subtotal, item count or weight — the bigger the discount.
 *
 * `tiers` is a list of {min, type, value}: `type` is 'percent' (off the cart
 * subtotal) or 'amount' (a fixed amount off, in the store's base currency).
 * The highest tier the cart reaches applies. A rule without a group applies
 * to every B2B customer (never to retail shoppers or guests).
 *
 * @property int|null    $id
 * @property string      $title
 * @property int|null    $group_id
 * @property string      $basis
 * @property array|null  $tiers
 * @property bool        $active
 * @property string|null $starts_on
 * @property string|null $ends_on
 */
class CartDiscountRule extends Model
{
    protected $table = 'cart_discount_rules';
    protected $timestamps = true;

    /** Deleting a rule moves it to the Trash; forceDelete() removes it. */
    protected $softDeletes = true;

    protected $fillable = [
        'title',
        'group_id',
        'basis',
        'tiers',
        'active',
        'starts_on',
        'ends_on',
    ];

    protected $casts = [
        'tiers'  => 'json',
        'active' => 'boolean',
    ];

    public const BASIS_SUBTOTAL = 'subtotal';
    public const BASIS_QUANTITY = 'quantity';
    public const BASIS_WEIGHT   = 'weight';

    public const TYPE_PERCENT = 'percent';
    public const TYPE_AMOUNT  = 'amount';

    /** @return string[] */
    public static function bases(): array
    {
        return [self::BASIS_SUBTOTAL, self::BASIS_QUANTITY, self::BASIS_WEIGHT];
    }

    /**
     * The free version has one subtotal tier per rule; more tiers and the
     * quantity and weight bases are Pro.
     *
     * @return string[]
     */
    public static function freeBases(): array
    {
        return [self::BASIS_SUBTOTAL];
    }

    /**
     * Tiers sorted by threshold, smallest first, with bad entries dropped.
     *
     * @return array<int, array{min: float, type: string, value: float}>
     */
    public function sortedTiers(): array
    {
        $tiers = [];

        foreach ((array) $this->tiers as $tier) {
            if (!is_array($tier)) {
                continue;
            }

            $type = (string) ($tier['type'] ?? '');

            if (!in_array($type, [self::TYPE_PERCENT, self::TYPE_AMOUNT], true)) {
                continue;
            }

            $tiers[] = [
                'min'   => max(0.0, (float) ($tier['min'] ?? 0)),
                'type'  => $type,
                'value' => max(0.0, (float) ($tier['value'] ?? 0)),
            ];
        }

        usort($tiers, static fn ($a, $b) => $a['min'] <=> $b['min']);

        return $tiers;
    }

    /**
     * Refused while the rule's group is itself in the Trash.
     */
    public function restore()
    {
        $groupId = (int) $this->group_id;

        if ($groupId > 0 && !Group::find($groupId) && Group::findWithTrashed($groupId)) {
            return false;
        }

        return parent::restore();
    }
}
