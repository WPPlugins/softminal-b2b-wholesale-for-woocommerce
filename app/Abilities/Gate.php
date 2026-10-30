<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;

/**
 * Who may call an ability, and which kinds are switched on.
 *
 * Each switch reads its setting first and then a filter, so a site owner can
 * pin it from wp-config or an MU plugin regardless of what the admin screen
 * says; the screen then shows that switch as locked.
 */
class Gate
{
    /** setting key => filter name, for every switch the screen shows. */
    public const SWITCHES = [
        'abilities_enabled'             => 'smb2b_abilities_enabled',
        'abilities_write_enabled'       => 'smb2b_abilities_write_enabled',
        'abilities_destructive_enabled' => 'smb2b_abilities_destructive_enabled',
        'abilities_require_confirm'     => 'smb2b_abilities_require_confirm',
        'abilities_pii_enabled'         => 'smb2b_abilities_pii_enabled',
    ];

    /** Reads, and AI Connect as a whole. */
    public static function enabled(): bool
    {
        return self::flag('abilities_enabled');
    }

    /** Create, update, assign, approve and restore. Off by default. */
    public static function writesEnabled(): bool
    {
        return self::enabled() && self::flag('abilities_write_enabled');
    }

    /** Trash and reject — on top of writes. Off by default. */
    public static function destructiveEnabled(): bool
    {
        return self::writesEnabled() && self::flag('abilities_destructive_enabled');
    }

    /**
     * Writes need the confirm_token their own preview returned (Decision 5).
     * On by default; off makes the preview advisory.
     */
    public static function requireConfirm(): bool
    {
        return self::flag('abilities_require_confirm');
    }

    /**
     * Customer data (emails, full names, VAT numbers, addresses, business
     * fields) reaches the assistant only when this is on. Off by default
     * (Decision 6).
     */
    public static function piiEnabled(): bool
    {
        return self::flag('abilities_pii_enabled');
    }

    /**
     * Whether a filter, not the setting, decides a switch — the admin screen
     * then shows it as locked rather than letting it appear to work.
     */
    public static function isForced(string $setting): bool
    {
        return isset(self::SWITCHES[$setting]) && has_filter(self::SWITCHES[$setting]) !== false;
    }

    public static function enabledIsForced(): bool
    {
        return self::isForced('abilities_enabled');
    }

    /**
     * The permission every B2B Suite ability shares: the dedicated agent
     * role, or anyone who can manage WooCommerce (see Access).
     */
    public static function canUse(): bool
    {
        return current_user_can(Access::CAP);
    }

    private static function flag(string $setting): bool
    {
        // Every name in SWITCHES is a literal smb2b_abilities_* hook.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
        return (bool) apply_filters(self::SWITCHES[$setting], Settings::get($setting) === 'yes');
    }
}
