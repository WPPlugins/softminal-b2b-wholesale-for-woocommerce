<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;

/**
 * One customer → one FluentCRM contact, with their B2B state as tags and
 * (when the module is on) their company attached.
 *
 * Idempotent: the payload, desired tags and defaults are hashed into the
 * contact's meta, and an unchanged hash is a no-op — so a backfill can be
 * re-run and event-driven syncs can fire freely without churning the CRM.
 * $suppress is the loop guard a write-back action raises while it acts, so
 * the events it causes do not sync (and re-trigger) mid-flight.
 */
class Contact
{
    public const HASH_META = '_smb2b_sync_hash';

    public static bool $suppress = false;

    public static function enabled(): bool
    {
        return Settings::get('crm_integration_enabled') === 'yes'
            && function_exists('FluentCrmApi')
            && SyncSettings::enabled();
    }

    /**
     * Create or update the contact for a customer. Returns the contact, or
     * null when nothing applies (integration off, no such user, suppressed).
     *
     * @return object|null FluentCrm\App\Models\Subscriber
     */
    public static function sync(int $userId, bool $force = false): ?object
    {
        if (self::$suppress || $userId <= 0 || !self::enabled()) {
            return null;
        }

        return self::write($userId, SyncSettings::all(), $force);
    }

    /**
     * The sync without the enabled/suppress gates — the backfill calls this
     * with the settings it was just handed, before they are flagged enabled.
     *
     * @param array<string, mixed> $settings SyncSettings::all() shape.
     * @return object|null
     */
    public static function write(int $userId, array $settings, bool $force = false): ?object
    {
        if (!function_exists('FluentCrmApi')) {
            return null;
        }

        $user = get_userdata($userId);

        if (!$user || !is_email($user->user_email)) {
            return null;
        }

        DataProvider::flush($userId);
        $payload = DataProvider::forUser($userId);
        $desired = Tags::desiredFor($payload);

        $existing = self::find($userId, (string) $user->user_email);

        $hash = md5(wp_json_encode([
            'payload'  => self::hashable($payload),
            'tags'     => $desired,
            'defaults' => [$settings['tags'] ?? [], $settings['lists'] ?? []],
            'company'  => Companies::available(),
        ]));

        if ($existing && !$force && fluentcrm_get_subscriber_meta((int) $existing->id, self::HASH_META) === $hash) {
            return $existing;
        }

        $data = \FluentCrm\App\Services\Helper::getWPMapUserInfo($user);
        $data['email']   = (string) $user->user_email;
        $data['user_id'] = $userId;
        $data['status']  = (string) ($settings['contact_status'] ?? 'subscribed');
        $data['tags']    = array_map('intval', (array) ($settings['tags'] ?? []));
        $data['lists']   = array_map('intval', (array) ($settings['lists'] ?? []));

        if (!$existing) {
            $data['source'] = 'B2B Suite';
        }

        // Never $forceUpdate: a suppressed (unsubscribed/bounced) contact must
        // not be resubscribed by a sync, and a subscribed one never downgraded.
        $subscriber = FluentCrmApi('contacts')->createOrUpdate($data);

        if (!$subscriber) {
            return null;
        }

        // A new contact under a double opt-in policy is asked to confirm;
        // sending never changes status — only the confirmation click does.
        if (!$existing && $data['status'] === 'pending' && $subscriber->status !== 'subscribed') {
            $subscriber->sendDoubleOptinEmail();
        }

        Tags::sync($subscriber, $desired);

        if (Companies::available()) {
            Companies::sync($subscriber, is_array($payload['company'] ?? null) ? $payload['company'] : null);
        }

        fluentcrm_update_subscriber_meta((int) $subscriber->id, self::HASH_META, $hash);

        return $subscriber;
    }

    /**
     * The contact for a user: by WP user id first (FluentCRM keeps that link
     * across email changes), then by email.
     *
     * @return object|null
     */
    public static function find(int $userId, string $email = ''): ?object
    {
        $subscriber = \FluentCrm\App\Models\Subscriber::where('user_id', $userId)->first();

        if (!$subscriber && $email !== '') {
            $subscriber = \FluentCrm\App\Models\Subscriber::where('email', $email)->first();
        }

        return $subscriber ?: null;
    }

    /**
     * The payload minus values that change without meaning a resync
     * (request-time URLs, the Pro flag), so the hash is stable.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function hashable(array $payload): array
    {
        unset($payload['urls'], $payload['pro']);

        return $payload;
    }
}
