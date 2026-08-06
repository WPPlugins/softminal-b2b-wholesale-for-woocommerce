<?php

namespace SoftminalB2B\Models;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * How much of something a buyer must order (FEATURES A5).
 *
 * Free ships per-product rules. Pro adds group-wide rules and order-value
 * minimums, which is why `group_id`, the global scope and `min_order_value`
 * exist here from the start rather than arriving as a later migration.
 *
 * @property int|null    $id
 * @property int|null    $group_id
 * @property string      $scope
 * @property int         $object_id
 * @property int|null    $min_qty
 * @property int|null    $max_qty
 * @property int|null    $step_qty
 * @property string|null $min_order_value
 * @property bool        $active
 */
class QuantityRule extends Model
{
    protected $table = 'quantity_rules';
    protected $timestamps = true;

    protected $fillable = [
        'group_id',
        'scope',
        'object_id',
        'min_qty',
        'max_qty',
        'step_qty',
        'min_order_value',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    /** A single product. */
    public const SCOPE_PRODUCT = 'product';

    /** Every product in a category — Pro. */
    public const SCOPE_CATEGORY = 'category';

    /** The whole order — Pro (minimum order value / total units). */
    public const SCOPE_GLOBAL = 'global';

    /**
     * Every scope the schema understands. Category and global are Pro — the
     * controller gates them; core still recognises the values so Pro can create
     * and core can enforce them without a schema change.
     *
     * @return string[]
     */
    public static function scopes(): array
    {
        return [self::SCOPE_PRODUCT, self::SCOPE_CATEGORY, self::SCOPE_GLOBAL];
    }

    /** Scopes the free version can create; the rest need Pro. */
    public static function freeScopes(): array
    {
        return [self::SCOPE_PRODUCT];
    }

    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    /**
     * Does this quantity satisfy the rule? Returns null when it does, or a
     * shopper-facing reason when it does not.
     *
     * The message names the product and the number to use, because "invalid
     * quantity" tells a buyer nothing about what to do next.
     */
    public function violationFor(int $qty, string $productName): ?string
    {
        $min  = $this->min_qty === null ? null : (int) $this->min_qty;
        $max  = $this->max_qty === null ? null : (int) $this->max_qty;
        $step = $this->step_qty === null ? null : (int) $this->step_qty;

        if ($min !== null && $qty < $min) {
            return sprintf(
                /* translators: 1: product name, 2: minimum quantity */
                __('%1$s has a minimum order of %2$d. Please increase the quantity.', 'softminal-b2b-wholesale-for-woocommerce'),
                $productName,
                $min
            );
        }

        if ($max !== null && $qty > $max) {
            return sprintf(
                /* translators: 1: product name, 2: maximum quantity */
                __('You can order at most %2$d of %1$s.', 'softminal-b2b-wholesale-for-woocommerce'),
                $productName,
                $max
            );
        }

        if ($step !== null && $step > 1) {
            // Steps count from the minimum, so a "packs of 6, minimum 12" rule
            // accepts 12, 18, 24 rather than 6, 12, 18.
            $offset = $min !== null ? $min : 0;

            if ((($qty - $offset) % $step) !== 0) {
                return sprintf(
                    /* translators: 1: product name, 2: step quantity, 3: nearest valid quantity */
                    __('%1$s is sold in packs of %2$d. Try %3$d instead.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $productName,
                    $step,
                    $this->nearestValid($qty)
                );
            }
        }

        return null;
    }

    /**
     * The closest quantity at or above $qty that satisfies min and step.
     */
    public function nearestValid(int $qty): int
    {
        $min  = $this->min_qty === null ? 1 : max(1, (int) $this->min_qty);
        $step = $this->step_qty === null ? 1 : max(1, (int) $this->step_qty);

        if ($qty <= $min) {
            return $min;
        }

        $steps = (int) ceil(($qty - $min) / $step);
        $value = $min + ($steps * $step);

        if ($this->max_qty !== null && $value > (int) $this->max_qty) {
            return (int) $this->max_qty;
        }

        return $value;
    }
}
