<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\RegistrationForm as RegistrationFormModel;
use SoftminalB2B\Services\Settings;

/**
 * A B2B applicant: a real WordPress user carrying an approval status and the
 * business details they registered with (FEATURES C1/C2).
 *
 * Stored in user meta rather than a table, matching the decision already taken
 * for group membership: these are user-scoped facts at user cardinality, and
 * WordPress indexes user meta lookups perfectly well at that size. The custom
 * tables are for pricing, companies, quotes and credit.
 */
class Applicant
{
    public const META_STATUS   = 'smb2b_status';
    public const META_BUSINESS = 'smb2b_business';
    public const META_APPLIED  = 'smb2b_applied_at';
    public const META_DECIDED  = 'smb2b_decided_at';
    public const META_REASON   = 'smb2b_decision_reason';
    /** The registration form the applicant used (absent for older applicants). */
    public const META_FORM     = 'smb2b_registration_form';

    public const STATUS_PENDING  = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /** @var array<string, int>|null Per-request memo for countByStatuses(). */
    private static $statusCounts = null;

    /**
     * The business fields the free version ships. B2BKing's free tier omitting
     * these is the single loudest complaint against it, so they are core, not
     * an upsell (FEATURES C1).
     *
     * @return array<string, array{label:string, required:bool, type:string}>
     */
    public static function fields(): array
    {
        /**
         * Filter the business fields on the B2B registration form.
         *
         * Each entry: key => [label, required(bool), type(text|tel|textarea)].
         * Pro's custom field builder registers through this same filter.
         *
         * @param array<string, array{label:string, required:bool, type:string}> $fields
         */
        return apply_filters('smb2b_registration_fields', [
            'company_name' => [
                'label'    => __('Company name', 'softminal-b2b-wholesale-for-woocommerce'),
                'required' => true,
                'type'     => 'text',
            ],
            'vat_number' => [
                'label'    => __('VAT or tax ID', 'softminal-b2b-wholesale-for-woocommerce'),
                'required' => false,
                'type'     => 'text',
            ],
            'phone' => [
                'label'    => __('Phone', 'softminal-b2b-wholesale-for-woocommerce'),
                'required' => true,
                'type'     => 'tel',
            ],
            'address' => [
                'label'    => __('Business address', 'softminal-b2b-wholesale-for-woocommerce'),
                'required' => false,
                'type'     => 'textarea',
            ],
        ]);
    }

    public static function statusOf(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        $status = get_user_meta($userId, self::META_STATUS, true);

        return $status === '' ? null : (string) $status;
    }

    /**
     * True only for applicants still waiting. Customers who never applied have
     * no status at all and are ordinary retail shoppers, not pending.
     */
    public static function isPending(int $userId): bool
    {
        return self::statusOf($userId) === self::STATUS_PENDING;
    }

    public static function isApproved(int $userId): bool
    {
        return self::statusOf($userId) === self::STATUS_APPROVED;
    }

    public static function isRejected(int $userId): bool
    {
        return self::statusOf($userId) === self::STATUS_REJECTED;
    }

    /**
     * @param array<string, string> $business
     */
    public static function markPending(int $userId, array $business, int $formId = 0): void
    {
        update_user_meta($userId, self::META_STATUS, self::STATUS_PENDING);
        update_user_meta($userId, self::META_BUSINESS, $business);

        if ($formId > 0) {
            update_user_meta($userId, self::META_FORM, $formId);
        }

        update_user_meta($userId, self::META_APPLIED, current_time('mysql'));
        delete_user_meta($userId, self::META_DECIDED);
        delete_user_meta($userId, self::META_REASON);

        self::flushStatusCounts();
    }

    /**
     * The group an applicant should join on approval: the group set on the
     * registration form they used, when it still exists, otherwise the store's
     * default registration group (Settings). Null means retail pricing.
     * Applicants from before forms recorded this get the store default, as
     * they always did.
     */
    public static function groupForApproval(int $userId): ?int
    {
        $formId = (int) get_user_meta($userId, self::META_FORM, true);
        $form   = $formId > 0 ? RegistrationFormModel::find($formId) : null;

        if ($form && $form->group_id && Group::find((int) $form->group_id)) {
            return (int) $form->group_id;
        }

        $default = (int) Settings::get('registration_default_group');

        return $default > 0 && Group::find($default) ? $default : null;
    }

    /**
     * Approving assigns the group, which is what actually turns B2B pricing on.
     */
    public static function approve(int $userId, ?int $groupId): bool
    {
        if (!get_userdata($userId)) {
            return false;
        }

        update_user_meta($userId, self::META_STATUS, self::STATUS_APPROVED);
        update_user_meta($userId, self::META_DECIDED, current_time('mysql'));
        delete_user_meta($userId, self::META_REASON);

        Group::assignUser($userId, $groupId);
        self::flushStatusCounts();

        do_action('smb2b_registration_approved', $userId, $groupId);

        return true;
    }

    public static function reject(int $userId, string $reason = ''): bool
    {
        if (!get_userdata($userId)) {
            return false;
        }

        update_user_meta($userId, self::META_STATUS, self::STATUS_REJECTED);
        update_user_meta($userId, self::META_DECIDED, current_time('mysql'));
        update_user_meta($userId, self::META_REASON, $reason);

        // A rejected applicant must lose any B2B pricing immediately.
        Group::assignUser($userId, null);
        self::flushStatusCounts();

        do_action('smb2b_registration_rejected', $userId, $reason);

        return true;
    }

    /**
     * Every stored business field, keyed by field key. Values are mostly
     * strings, but a file field stores a list of `['name' => ..., 'path' => ...]`
     * arrays (see Privacy::erase(), which deletes those from storage).
     *
     * @return array<string, mixed>
     */
    public static function business(int $userId): array
    {
        $business = get_user_meta($userId, self::META_BUSINESS, true);

        return is_array($business) ? $business : [];
    }

    /**
     * One page of applicants in a status, newest first, optionally searched by
     * login, email or display name. The caller validates $status.
     */
    public static function search(string $status, int $page, int $perPage, string $search = ''): \WP_User_Query
    {
        $args = [
            'meta_key'   => self::META_STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value' => $status, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'number'     => $perPage,
            'paged'      => $page,
            'orderby'    => 'registered',
            'order'      => 'DESC',
        ];

        if ($search !== '') {
            $args['search']         = '*' . $search . '*';
            $args['search_columns'] = ['user_login', 'user_email', 'display_name'];
        }

        return new \WP_User_Query($args);
    }

    public static function countPending(): int
    {
        return self::countByStatuses()[self::STATUS_PENDING] ?? 0;
    }

    public static function countByStatus(string $status): int
    {
        return self::countByStatuses()[$status] ?? 0;
    }

    /**
     * All applicant status counts in a single grouped query.
     *
     * The dashboard needs pending, approved and rejected together, and used to
     * pay for each with its own WP_User_Query — four scans of the status meta,
     * one of them a duplicate. One GROUP BY answers all of them. `meta_value`
     * is unindexed in core, so the scan is unavoidable; doing it once instead of
     * four times is the win. Memoised per request because the dashboard reads
     * these through more than one path.
     *
     * @return array<string, int> status => count
     */
    public static function countByStatuses(): array
    {
        if (self::$statusCounts !== null) {
            return self::$statusCounts;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_value AS status, COUNT(*) AS total
                 FROM {$wpdb->usermeta}
                 WHERE meta_key = %s
                 GROUP BY meta_value",
                self::META_STATUS
            ),
            ARRAY_A
        );

        $counts = [
            self::STATUS_PENDING  => 0,
            self::STATUS_APPROVED => 0,
            self::STATUS_REJECTED => 0,
        ];

        foreach ($rows ?: [] as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return self::$statusCounts = $counts;
    }

    /**
     * Drop the memoised status counts. Called whenever an applicant's status
     * changes so a later read in the same process (a CLI run, a request that
     * both mutates and reports) does not return a stale tally.
     */
    private static function flushStatusCounts(): void
    {
        self::$statusCounts = null;
    }
}
