<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\AbilityLog;
use SoftminalB2B\Services\Settings;

/**
 * AI Connect's audit trail (smb2b_ability_log). Writes and dry runs are always
 * logged (Phase 2); reads only while PII mode is on, as the record of customer
 * data leaving the site (Decision 20).
 *
 * Rows keep inputs and changes in full — the table is admin-only — with
 * secrets removed before storage. PII is masked only when the log is read
 * back to an assistant with PII mode off (Decision 19).
 */
class Audit
{
    public const DEFAULT_RETENTION_DAYS = 90;

    /**
     * @param array<string, mixed>      $input
     * @param array<int, mixed>|null    $changes Per-item before/after (writes).
     */
    public static function record(
        string $ability,
        string $status,
        array $input,
        string $summary = '',
        ?array $changes = null,
        int $itemCount = 0,
        int $durationMs = 0
    ): ?int {
        $connection = Caller::connection();

        $log = AbilityLog::create([
            'ability'         => $ability,
            'actor_id'        => get_current_user_id(),
            'connection_uuid' => $connection['uuid'] ?? null,
            'channel'         => Caller::channel(),
            'status'          => $status,
            'input'           => Secrets::redact($input),
            'output_summary'  => mb_substr($summary, 0, 1000),
            'changes'         => $changes === null ? null : Secrets::redact($changes),
            'item_count'      => max(0, $itemCount),
            'duration_ms'     => max(0, $durationMs),
        ]);

        return $log ? (int) $log->id : null;
    }

    public static function retentionDays(): int
    {
        return max(0, (int) Settings::get('abilities_log_retention_days', self::DEFAULT_RETENTION_DAYS));
    }

    /**
     * Drop rows older than the retention window (0 keeps everything). Runs
     * from the daily housekeeping.
     */
    public static function prune(): int
    {
        $days = self::retentionDays();

        if ($days === 0) {
            return 0;
        }

        global $wpdb;

        $table  = AbilityLog::table();
        $cutoff = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - $days * DAY_IN_SECONDS);

        // $table is the model's own prefixed table name, not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $deleted = (int) $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE created_at < %s", $cutoff));

        if ($deleted > 0) {
            AbilityLog::flushCache();
        }

        return $deleted;
    }

    /**
     * Mask anything that identifies a person in a logged value, for the
     * assistant-facing log while PII mode is off: email addresses anywhere,
     * and the values of keys that name or locate someone.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function maskPii($value, string $key = '')
    {
        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = self::maskPii($v, is_string($k) ? $k : $key);
            }

            return $out;
        }

        if (!is_string($value)) {
            return $value;
        }

        if (preg_match('/(email|first_name|last_name|full_name|phone|address|vat|postcode|city|company_name)/i', $key)) {
            return $value === '' ? '' : '[hidden]';
        }

        return (string) preg_replace('/[^\s@]+@[^\s@]+/', '[email hidden]', $value);
    }
}
