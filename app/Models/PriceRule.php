<?php

namespace SoftminalB2B\Models;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Support\Schedule;
use SoftminalB2B\Compat\Multilingual;
use SoftminalB2B\Install;
use SoftminalB2B\Models\Concerns\InvalidatesPricing;

/**
 * One price adjustment. The Pricing\Resolver (week 2-3) walks these in
 * precedence order; nothing else may mutate Woo prices.
 *
 * @property int|null    $id
 * @property int|null    $group_id
 * @property string      $scope
 * @property int         $object_id
 * @property string      $type
 * @property string      $value
 * @property int         $min_qty
 * @property int|null    $max_qty
 * @property int         $priority
 * @property bool        $active
 */
class PriceRule extends Model
{
    use InvalidatesPricing {
        delete as private trashAndInvalidate;
        restore as private restoreAndInvalidate;
    }

    protected $table = 'price_rules';
    protected $timestamps = true;

    /** Deleting a rule moves it to the Trash (DB 1.10.0); forceDelete() removes it. */
    protected $softDeletes = true;

    protected $fillable = [
        'group_id',
        'scope',
        'object_id',
        'type',
        'value',
        'min_qty',
        'max_qty',
        'priority',
        'active',
        // Optional start/end dates (DB 1.12.0), inclusive, site timezone.
        'starts_on',
        'ends_on',
        // Nullable rule ownership (DB 1.8.0) — the Dokan bridge stamps a vendor's
        // own rules in Phase 5 self-service; admin-owned rules leave them null.
        'owner_id',
        'owner_type',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public const SCOPE_GLOBAL   = 'global';
    public const SCOPE_CATEGORY = 'category';
    public const SCOPE_TAG      = 'tag';
    public const SCOPE_PRODUCT  = 'product';
    public const SCOPE_CUSTOMER = 'customer';

    /**
     * A whole marketplace vendor's catalogue (`object_id` = the vendor's WP user
     * id). Recognised by core so a vendor rule persists and enforces without a
     * schema change, but only ever created when the Dokan bridge is active — the
     * admin rule screens surface the "Vendor" scope off the API's vendor flag.
     * No new column: the generic `object_id` holds the vendor id.
     */
    public const SCOPE_VENDOR   = 'vendor';

    public const TYPE_FIXED      = 'fixed';
    public const TYPE_PERCENT    = 'percent';
    public const TYPE_AMOUNT_OFF = 'amount_off';

    /**
     * Rule counts for every group at once: group id => count, matching the
     * unfiltered per-group count it replaces (active and paused rules alike,
     * trashed rules excluded).
     *
     * @return array<int, int>
     */
    public static function countsByGroup(): array
    {
        global $wpdb;

        $table = Install::tableName('price_rules');

        // $table is a plugin-owned identifier from Install::tableName(), not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( "SELECT group_id, COUNT(*) AS total FROM `{$table}` WHERE deleted_at IS NULL GROUP BY group_id", ARRAY_A );

        $counts = [];

        foreach ($rows ?: [] as $row) {
            $counts[(int) $row['group_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Validate and normalise rule input — the one validator for the admin
     * API and AI Connect. Values are read as the REST API delivers them (a
     * missing key is null). Vendor ownership is the caller's concern: only a
     * request knows whether a self-service vendor is acting.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|string Attributes, or an error message.
     */
    public static function validate(array $input): array|string
    {
        $scope = sanitize_key((string) ($input['scope'] ?? null));

        if (!in_array($scope, self::scopes(), true)) {
            return __('Choose what this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $type = sanitize_key((string) ($input['type'] ?? null));

        if (!in_array($type, self::types(), true)) {
            return __('Choose whether this is a percentage, an amount off, or a fixed price.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $value = (float) ($input['value'] ?? null);

        if ($value < 0) {
            return __('The value cannot be negative.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($type === self::TYPE_PERCENT && $value > 100) {
            return __('A percentage discount cannot be more than 100%.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $groupId = $input['group_id'] ?? null;
        $groupId = ($groupId === null || $groupId === '') ? null : (int) $groupId;

        // Customer rules are group-independent; everything else needs a group.
        if ($scope === self::SCOPE_CUSTOMER) {
            $groupId = null;
        } elseif ($groupId === null || !Group::find($groupId)) {
            return __('Choose which customer group this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $objectId = (int) ($input['object_id'] ?? null);

        if ($scope !== self::SCOPE_GLOBAL && $objectId <= 0) {
            return __('Choose what this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Store the default-language id so the rule is language-agnostic: it
        // then applies whichever translation the shopper is viewing.
        if ($scope === self::SCOPE_PRODUCT) {
            $objectId = Multilingual::productId($objectId);
        } elseif ($scope === self::SCOPE_CATEGORY) {
            $objectId = Multilingual::termId($objectId, 'product_cat');
        } elseif ($scope === self::SCOPE_TAG) {
            $objectId = Multilingual::termId($objectId, 'product_tag');
        }

        $minQty = max(1, (int) (($input['min_qty'] ?? null) ?: 1));
        $maxQty = $input['max_qty'] ?? null;
        $maxQty = ($maxQty === null || $maxQty === '') ? null : (int) $maxQty;

        if ($maxQty !== null && $maxQty < $minQty) {
            return __('The maximum quantity must be higher than the minimum.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Dates are optional and only touched when the input carries them, so
        // an update that doesn't mention them (e.g. from AI Connect) keeps
        // the rule's schedule.
        $dates = [];

        if (array_key_exists('starts_on', $input) || array_key_exists('ends_on', $input)) {
            $schedule = Schedule::fromRequest($input['starts_on'] ?? null, $input['ends_on'] ?? null);

            if (is_string($schedule)) {
                return $schedule;
            }

            // A vendor's rules are read by the Dokan bridge, which doesn't
            // know about dates; keep them unscheduled.
            if ($scope === self::SCOPE_VENDOR && ($schedule[0] !== null || $schedule[1] !== null)) {
                return __('Vendor rules can’t have start or end dates.', 'softminal-b2b-wholesale-for-woocommerce');
            }

            $dates = ['starts_on' => $schedule[0], 'ends_on' => $schedule[1]];
        }

        return $dates + [
            'group_id'  => $groupId,
            'scope'     => $scope,
            'object_id' => $scope === self::SCOPE_GLOBAL ? 0 : $objectId,
            'type'      => $type,
            'value'     => $value,
            'min_qty'   => $minQty,
            'max_qty'   => $maxQty,
            'priority'  => (int) ($input['priority'] ?? null),
            'active'    => ($input['active'] ?? null) === null ? 1 : (int) (bool) $input['active'],
        ];
    }

    /**
     * Move the rule to the Trash — except a marketplace vendor's own rule,
     * which is removed outright (Decision 37): Dokan bridge versions that
     * predate the Trash read vendor rules with their own query and would keep
     * applying a trashed one, and vendors have no Trash to restore from.
     */
    public function delete()
    {
        if ($this->scope === self::SCOPE_VENDOR) {
            return $this->forceDelete();
        }

        return $this->trashAndInvalidate();
    }

    /**
     * Bring a trashed rule back — refused while its group is itself in the
     * Trash, since a live rule on a trashed group would price for nobody and
     * vanish again from every list. Restore the group instead.
     */
    public function restore()
    {
        $groupId = (int) $this->group_id;

        if ($groupId > 0 && !Group::find($groupId) && Group::findWithTrashed($groupId)) {
            return false;
        }

        return $this->restoreAndInvalidate();
    }

    /**
     * Most specific first — the resolver's precedence order.
     *
     * @return string[]
     */
    public static function scopes(): array
    {
        return [
            self::SCOPE_CUSTOMER,
            self::SCOPE_PRODUCT,
            self::SCOPE_TAG,
            self::SCOPE_CATEGORY,
            self::SCOPE_VENDOR,
            self::SCOPE_GLOBAL,
        ];
    }

    /**
     * @return string[]
     */
    public static function types(): array
    {
        return [self::TYPE_FIXED, self::TYPE_PERCENT, self::TYPE_AMOUNT_OFF];
    }

    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public static function activeForGroup(?int $groupId)
    {
        $query = static::where('active', '=', 1);

        return $groupId === null
            ? $query->whereNull('group_id')->get()
            : $query->andWhere('group_id', '=', $groupId)->get();
    }

    /**
     * Whether this rule's quantity band contains $qty.
     */
    public function matchesQuantity(int $qty): bool
    {
        $min = (int) ($this->min_qty ?? 1);
        $max = $this->max_qty === null ? null : (int) $this->max_qty;

        return $qty >= $min && ($max === null || $qty <= $max);
    }
}
