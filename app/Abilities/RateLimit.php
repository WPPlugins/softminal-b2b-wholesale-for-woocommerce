<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A runaway agent gets rate_limited errors, not an unbounded rule spree
 * (Decision 14). The first trip per actor in 24 hours also emails the site
 * administrator. No auto-pause: that is a follow-up if real runaways show up.
 */
class RateLimit
{
    public const DEFAULT_PER_MINUTE = 60;

    public static function perMinute(): int
    {
        return max(1, (int) apply_filters('smb2b_abilities_write_rate', self::DEFAULT_PER_MINUTE));
    }

    /**
     * Count one write call for the current user; false once over the limit.
     */
    public static function hit(): bool
    {
        $actor = get_current_user_id();
        $key   = 'smb2b_ab_rate_' . $actor . '_' . gmdate('YmdHi');
        $count = (int) get_transient($key) + 1;

        set_transient($key, $count, 2 * MINUTE_IN_SECONDS);

        if ($count <= self::perMinute()) {
            return true;
        }

        self::alertOnce($actor);

        return false;
    }

    private static function alertOnce(int $actor): void
    {
        $flag = 'smb2b_ab_rate_alerted_' . $actor;

        if (get_transient($flag)) {
            return;
        }

        set_transient($flag, 1, DAY_IN_SECONDS);

        $user = get_userdata($actor);
        $name = $user ? $user->display_name : (string) $actor;

        wp_mail(
            (string) get_option('admin_email'),
            sprintf(
                /* translators: %s: site name */
                __('[%s] An AI assistant hit the B2B Suite write limit', 'softminal-b2b-wholesale-for-woocommerce'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES)
            ),
            sprintf(
                /* translators: 1: user name, 2: writes per minute, 3: AI Connect settings URL */
                __("%1\$s made more than %2\$d AI Connect changes in one minute, so further changes are being refused for now.\n\nIf you didn't expect this, turn off changes for AI assistants or revoke the connection:\n%3\$s", 'softminal-b2b-wholesale-for-woocommerce'),
                $name,
                self::perMinute(),
                admin_url('admin.php?page=softminal-b2b-wholesale-for-woocommerce#/settings/ai-connect')
            )
        );
    }
}
