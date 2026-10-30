<?php

namespace SoftminalB2B\Support;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Services\Settings;

class ReviewPrompt
{
    /** Per-user dismissal flag. */
    private const META = 'smb2b_review_dismissed';

    /** When the store finished setup (Unix time) — the prompt waits a few days after it. */
    private const COMPLETED_OPTION = 'smb2b_setup_completed_at';

    public const DEFAULT_DELAY_DAYS = 3;

    private const REVIEW_URL = 'https://wordpress.org/support/plugin/softminal-b2b-wholesale-for-woocommerce/reviews/#new-post';

    /**
     * The shape the SPA consumes from `/status`.
     *
     * @return array<string,mixed>
     */
    public static function payload(): array
    {
        return [
            'eligible' => self::eligible(),
            'url'      => self::REVIEW_URL,
        ];
    }

    /**
     * Show the prompt only to a merchant who finished setup a few days ago
     * (they have used the store, not just installed it), has at least one
     * group, and hasn't dismissed it.
     */
    private static function eligible(): bool
    {
        if (get_user_meta(get_current_user_id(), self::META, true)) {
            return false;
        }

        if (Settings::get('setup_complete') !== 'yes') {
            return false;
        }

        $completedAt = (int) get_option(self::COMPLETED_OPTION, 0);

        // Finished setup before this was recorded: start the clock now, so
        // they wait like everyone else rather than seeing it straight away.
        if ($completedAt === 0) {
            self::markSetupComplete();
            return false;
        }

        /**
         * Days after setup is completed before the review prompt may show.
         *
         * @param int $days
         */
        $days = max(0, (int) apply_filters('smb2b_review_prompt_delay_days', self::DEFAULT_DELAY_DAYS));

        if (time() - $completedAt < $days * DAY_IN_SECONDS) {
            return false;
        }

        return count(Group::all()) > 0;
    }

    /**
     * Persist the per-user dismissal (whether they reviewed or chose "later").
     */
    /**
     * Record when setup finished; the first completion counts, so re-running
     * the wizard doesn't push the prompt back.
     */
    public static function markSetupComplete(): void
    {
        if (!get_option(self::COMPLETED_OPTION)) {
            update_option(self::COMPLETED_OPTION, time(), false);
        }
    }

    public static function dismiss(): void
    {
        update_user_meta(get_current_user_id(), self::META, '1');
    }
}
