<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * When each identity last used AI Connect (Decision 39): user, connection,
 * channel, time and today's call count — never inputs or customer data.
 *
 * This is how the AI Connect screen can say "Connected — last used 5 min ago
 * by Claude Code". The audit log can't: reads are only logged while PII mode
 * is on (Decision 20), so a read-only connection would leave no trace there.
 */
class Usage
{
    private const OPTION      = 'smb2b_ability_usage';
    private const MAX_ENTRIES = 20;

    /** A connection used within this window counts as "connected". */
    public const ACTIVE_DAYS = 30;

    public static function touch(string $ability): void
    {
        $userId     = get_current_user_id();
        $connection = Caller::connection();
        $channel    = Caller::channel();
        $key        = $userId . '|' . ($connection['uuid'] ?? '') . '|' . $channel;
        $now        = current_time('mysql');
        $today      = substr($now, 0, 10);

        $entries = self::all();
        $entry   = $entries[$key] ?? ['calls_today' => 0, 'calls_total' => 0, 'day' => $today];

        if (($entry['day'] ?? '') !== $today) {
            $entry['calls_today'] = 0;
            $entry['day']         = $today;
        }

        $entries[$key] = [
            'user_id'         => $userId,
            'connection_uuid' => $connection['uuid'] ?? null,
            'connection_name' => $connection['name'] ?? null,
            'channel'         => $channel,
            'last_ability'    => $ability,
            'last_used'       => $now,
            'day'             => $today,
            'calls_today'     => (int) $entry['calls_today'] + 1,
            'calls_total'     => (int) $entry['calls_total'] + 1,
        ];

        // Keep the most recent identities only; the option stays small.
        uasort($entries, static fn ($a, $b) => strcmp((string) $b['last_used'], (string) $a['last_used']));
        $entries = array_slice($entries, 0, self::MAX_ENTRIES, true);

        update_option(self::OPTION, $entries, false);
    }

    /**
     * Most recent first.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $entries = get_option(self::OPTION, []);

        return is_array($entries) ? $entries : [];
    }

    /**
     * Identities that used AI Connect within ACTIVE_DAYS.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function active(): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - self::ACTIVE_DAYS * DAY_IN_SECONDS);

        return array_values(array_filter(
            self::all(),
            static fn ($entry) => (string) ($entry['last_used'] ?? '') >= $cutoff
        ));
    }
}
