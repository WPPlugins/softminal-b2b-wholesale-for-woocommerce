<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;
use SoftminalB2B\Menu;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Registration\RegistrationForm;
use SoftminalB2B\Storefront\BulkOrderForm;
use SoftminalB2B\Support\StorefrontPages;
use SoftminalB2B\Support\Tier;

/**
 * The B2B facts about one customer, in one shape, for everything the bridge
 * shows FluentCRM: smart codes, the contact panel, segments, triggers.
 *
 * Core reads what it owns — it created every table (Install::tables()), so
 * company membership and the raw credit columns are read here directly with
 * no Pro coupling. Pro answers `smb2b_crm_payload` to add what only its
 * services can derive (ledger balances, overdue, quotes). Memoised per
 * request; flush() when a user's B2B state changes mid-request.
 */
class DataProvider
{
    public const FILTER = 'smb2b_crm_payload';

    /** @var array<int, array<string, mixed>> */
    private static array $memo = [];

    /**
     * @return array<string, mixed>
     */
    public static function forUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        if (isset(self::$memo[$userId])) {
            return self::$memo[$userId];
        }

        $user = get_userdata($userId);

        if (!$user) {
            return [];
        }

        $group   = Group::forUser($userId);
        $company = self::company($userId);

        $payload = [
            'user_id'      => $userId,
            'email'        => (string) $user->user_email,
            'display_name' => (string) $user->display_name,
            'pro'          => Tier::isPro(),
            'group'        => $group ? [
                'id'   => (int) $group->id,
                'name' => (string) $group->name,
                'slug' => (string) $group->slug,
            ] : null,
            'approval'     => [
                'status'     => Applicant::statusOf($userId),
                'applied_at' => self::meta($userId, Applicant::META_APPLIED),
                'decided_at' => self::meta($userId, Applicant::META_DECIDED),
                'reason'     => self::meta($userId, Applicant::META_REASON),
            ],
            'business'     => Applicant::business($userId),
            'company'      => $company,
            // Raw columns only; Pro fills in what the ledger derives.
            'credit'       => $company ? self::creditColumns((int) $company['id']) : null,
            'quotes'       => ['open_count' => 0, 'latest' => null],
            'urls'         => [
                'account'      => StorefrontPages::accountUrl(),
                'registration' => StorefrontPages::url(RegistrationForm::SHORTCODE, 'smb2b/registration-form'),
                'price_list'   => StorefrontPages::url(BulkOrderForm::SHORTCODE, 'smb2b/bulk-order-form'),
                'admin_customer' => Menu::url('customers'),
            ],
        ];

        /**
         * Filter the B2B payload the FluentCRM bridge exposes for one customer.
         * Pro adds ledger-derived credit figures and the quotes snapshot here;
         * add-ons can add their own keys.
         *
         * @param array<string, mixed> $payload
         * @param int                  $userId
         */
        $payload = (array) apply_filters('smb2b_crm_payload', $payload, $userId); // self::FILTER

        self::$memo[$userId] = $payload;

        return $payload;
    }

    public static function flush(?int $userId = null): void
    {
        if ($userId === null) {
            self::$memo = [];
            return;
        }

        unset(self::$memo[$userId]);
    }

    /**
     * A money string safe for email and plain text: no HTML, no entities.
     * (The documented wc_price rule — entities have leaked into REST money
     * fields twice before.)
     */
    public static function money(float $amount): string
    {
        if (!function_exists('wc_price')) {
            return number_format($amount, 2);
        }

        return html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * The one company a user belongs to (membership is exclusive), with their
     * role — read straight from the core-owned tables.
     *
     * @return array<string, mixed>|null
     */
    private static function company(int $userId): ?array
    {
        global $wpdb;

        $members   = Install::tableName('company_users');
        $companies = Install::tableName('companies');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT c.id, c.name, c.vat_number, c.vat_status, c.group_id, m.role
             FROM %i m INNER JOIN %i c ON c.id = m.company_id
             WHERE m.user_id = %d
             LIMIT 1',
            $members,
            $companies,
            $userId
        ));

        if (!$row) {
            return null;
        }

        return [
            'id'         => (int) $row->id,
            'name'       => (string) $row->name,
            'vat_number' => (string) ($row->vat_number ?? ''),
            'vat_status' => (string) ($row->vat_status ?? 'unchecked'),
            'group_id'   => $row->group_id ? (int) $row->group_id : null,
            'role'       => (string) $row->role,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function creditColumns(int $companyId): ?array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, credit_limit, terms_days FROM %i WHERE company_id = %d LIMIT 1',
            Install::tableName('credit_accounts'),
            $companyId
        ));

        if (!$row) {
            return null;
        }

        return [
            'account_id' => (int) $row->id,
            'limit'      => (float) $row->credit_limit,
            'terms_days' => (int) $row->terms_days,
        ];
    }

    private static function meta(int $userId, string $key): ?string
    {
        $value = get_user_meta($userId, $key, true);

        return ($value === '' || $value === false) ? null : (string) $value;
    }
}
