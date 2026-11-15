<?php

namespace SoftminalB2B\Support;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;

/**
 * Start and end dates on price rules and Buy X get Y deals (roadmap G6,
 * DB 1.12.0). Both are optional, inclusive calendar dates in the site's
 * timezone: a rule with no dates always applies, as before.
 *
 * Every place that loads rules to price a product or reward a cart filters
 * through here, so a scheduled rule turns on and off the same way everywhere.
 */
class Schedule
{
    /** @var array<string, bool> table => has scheduled rows, per request */
    private static array $anyMemo = [];

    /** Today's date in the site's timezone (Y-m-d). */
    public static function today(): string
    {
        return wp_date('Y-m-d');
    }

    /**
     * The SQL condition for "live today", to AND into a raw query on
     * price_rules or bogo_rules. Prepared, so the caller can concatenate it.
     */
    public static function sqlClause(string $alias = ''): string
    {
        global $wpdb;

        $p     = $alias !== '' ? $alias . '.' : '';
        $today = self::today();

        // $p is a fixed table alias from the caller (code, not input); the dates are prepared.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $wpdb->prepare(
            "({$p}starts_on IS NULL OR {$p}starts_on <= %s) AND ({$p}ends_on IS NULL OR {$p}ends_on >= %s)",
            $today,
            $today
        );
        // phpcs:enable
    }

    /**
     * Whether a loaded rule (model or row array) is live today.
     *
     * @param object|array<string, mixed> $rule
     */
    public static function isLive($rule): bool
    {
        $starts = is_array($rule) ? ($rule['starts_on'] ?? null) : ($rule->starts_on ?? null);
        $ends   = is_array($rule) ? ($rule['ends_on'] ?? null) : ($rule->ends_on ?? null);
        $today  = self::today();

        if ($starts && (string) $starts > $today) {
            return false;
        }

        return !($ends && (string) $ends < $today);
    }

    /**
     * Where a rule stands against its dates: 'always' (no dates), 'scheduled'
     * (starts later), 'running' (inside its dates) or 'ended'.
     *
     * @param object|array<string, mixed> $rule
     */
    public static function state($rule): string
    {
        $starts = is_array($rule) ? ($rule['starts_on'] ?? null) : ($rule->starts_on ?? null);
        $ends   = is_array($rule) ? ($rule['ends_on'] ?? null) : ($rule->ends_on ?? null);

        if (!$starts && !$ends) {
            return 'always';
        }

        $today = self::today();

        if ($starts && (string) $starts > $today) {
            return 'scheduled';
        }

        return $ends && (string) $ends < $today ? 'ended' : 'running';
    }

    /**
     * Whether any rule in the table has a date set. Lets price caches roll
     * over daily only on stores that actually schedule rules.
     */
    public static function anyScheduled(string $table = 'price_rules'): bool
    {
        if (isset(self::$anyMemo[$table])) {
            return self::$anyMemo[$table];
        }

        // Cached per pricing version, which every rule write bumps, so a
        // cache hit costs no query.
        $cacheKey = sprintf('smb2b_any_sched:%s:%d', $table, \SoftminalB2B\Pricing\Resolver::version());
        $cached   = wp_cache_get($cacheKey, 'smb2b_pricing');

        if (is_array($cached) && isset($cached['any'])) {
            return self::$anyMemo[$table] = (bool) $cached['any'];
        }

        global $wpdb;

        $name = Install::tableName($table);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$name}` WHERE deleted_at IS NULL AND (starts_on IS NOT NULL OR ends_on IS NOT NULL)");

        wp_cache_set($cacheKey, ['any' => $count > 0], 'smb2b_pricing', HOUR_IN_SECONDS);

        return self::$anyMemo[$table] = $count > 0;
    }

    /**
     * A cache-key part that changes at midnight when price rules are
     * scheduled, and stays constant otherwise.
     */
    public static function cacheDay(): string
    {
        return self::anyScheduled('price_rules') ? str_replace('-', '', self::today()) : '0';
    }

    public static function flush(): void
    {
        self::$anyMemo = [];
    }

    /**
     * Validate a pair of optional dates from a request: returns
     * [starts_on, ends_on] (Y-m-d or null) or an error message.
     *
     * @return array{0: ?string, 1: ?string}|string
     */
    public static function fromRequest($starts, $ends)
    {
        $starts = self::date($starts);
        $ends   = self::date($ends);

        if ($starts === false || $ends === false) {
            return __('Enter dates as YYYY-MM-DD.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($starts !== null && $ends !== null && $ends < $starts) {
            return __('The end date must be on or after the start date.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return [$starts, $ends];
    }

    /**
     * @return string|null|false Y-m-d, null when empty, false when invalid.
     */
    private static function date($value)
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        $value = substr(sanitize_text_field((string) $value), 0, 10);
        $parts = explode('-', $value);

        if (count($parts) !== 3 || !checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
            return false;
        }

        return $value;
    }
}
