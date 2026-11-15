<?php

namespace SoftminalB2B\Support;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\BogoRule;
use SoftminalB2B\Models\CartDiscountRule;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Models\QuantityRule;

/**
 * Retention for trashed groups and price rules (DB 1.10.0), and quantity
 * rules and Buy X get Y deals (DB 1.11.0). Deleting any of them moves it to
 * the Trash; the daily housekeeping run removes anything that has
 * sat there longer than the retention window, as WordPress does for posts.
 */
class Trash
{
    public const DEFAULT_RETENTION_DAYS = 30;

    /** 0 keeps trashed items until someone deletes them permanently. */
    public static function retentionDays(): int
    {
        return max(0, (int) apply_filters('smb2b_trash_retention_days', self::DEFAULT_RETENTION_DAYS));
    }

    /**
     * When a row trashed at $deletedAt will be purged, or null if never.
     */
    public static function purgesAt(?string $deletedAt): ?string
    {
        $days = self::retentionDays();

        if ($days === 0 || !$deletedAt) {
            return null;
        }

        $time = strtotime($deletedAt);

        return $time ? gmdate('Y-m-d H:i:s', $time + $days * DAY_IN_SECONDS) : null;
    }

    /**
     * Permanently remove what has outlived the retention window. Groups go
     * first, taking their own rules with them.
     *
     * @return array{groups: int, rules: int, quantity_rules: int, deals: int, cart_discounts: int}
     */
    public static function purge(): array
    {
        $days   = self::retentionDays();
        $purged = ['groups' => 0, 'rules' => 0, 'quantity_rules' => 0, 'deals' => 0, 'cart_discounts' => 0];

        if ($days === 0) {
            return $purged;
        }

        $cutoff = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - $days * DAY_IN_SECONDS);

        foreach (Group::where('deleted_at', '<', $cutoff)->onlyTrashed()->get() as $group) {
            if ($group->forceDelete()) {
                $purged['groups']++;
            }
        }

        foreach (PriceRule::where('deleted_at', '<', $cutoff)->onlyTrashed()->get() as $rule) {
            if ($rule->forceDelete()) {
                $purged['rules']++;
            }
        }

        foreach (QuantityRule::where('deleted_at', '<', $cutoff)->onlyTrashed()->get() as $rule) {
            if ($rule->forceDelete()) {
                $purged['quantity_rules']++;
            }
        }

        foreach (BogoRule::where('deleted_at', '<', $cutoff)->onlyTrashed()->get() as $rule) {
            if ($rule->forceDelete()) {
                $purged['deals']++;
            }
        }

        foreach (CartDiscountRule::where('deleted_at', '<', $cutoff)->onlyTrashed()->get() as $rule) {
            if ($rule->forceDelete()) {
                $purged['cart_discounts']++;
            }
        }

        return $purged;
    }
}
