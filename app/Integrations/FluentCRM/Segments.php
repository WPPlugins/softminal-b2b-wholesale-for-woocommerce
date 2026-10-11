<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Support\Tier;

/**
 * B2B facts as FluentCRM campaign segments and automation conditions:
 * "every Tier-3 wholesaler", "approved customers in these companies",
 * "credit limit over 5,000". One query provider serves both — FluentCRM
 * assesses an automation condition by running the same filter for a single
 * contact, exactly as its WooCommerce integration does.
 *
 * Every filter resolves to a set of WP user ids from our tables and then
 * constrains `subscribers.user_id`. Anything unparseable **fails closed**
 * (`1 = 0`): a segment that cannot be applied must never widen a campaign's
 * audience to everyone. Segments are free FluentCRM; conditions are only
 * evaluated by FluentCRM Pro.
 */
class Segments
{
    public const PROVIDER = Bridge::PROVIDER;

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('fluentcrm_advanced_filter_options', [self::class, 'filterOptions']);
        add_action('fluentcrm_contacts_filter_' . self::PROVIDER, [self::class, 'apply'], 10, 2);
        add_filter('fluentcrm_automation_condition_groups', [self::class, 'conditionGroups'], 10, 2);
        add_filter('fluentcrm_automation_conditions_assess_' . self::PROVIDER, [self::class, 'assess'], 10, 3);
    }

    // ------------------------------------------------------------ declaration

    /**
     * @param array<string, mixed> $groups
     * @return array<string, mixed>
     */
    public static function filterOptions($groups)
    {
        $groups[self::PROVIDER] = [
            'label'    => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'value'    => self::PROVIDER,
            'children' => self::items(),
        ];

        return $groups;
    }

    /**
     * @param array<string, mixed> $groups
     * @param mixed $funnel
     * @return array<string, mixed>
     */
    public static function conditionGroups($groups, $funnel = null)
    {
        $groups[self::PROVIDER] = [
            'label'    => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'value'    => self::PROVIDER,
            'children' => self::items(),
        ];

        return $groups;
    }

    /**
     * The filterable properties: core's own, the Pro-feature columns core
     * owns (shown only with Pro), plus whatever Pro/add-ons declare through
     * `smb2b_crm_segment_options` and apply through
     * `smb2b_crm_segment_apply_{property}`.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function items(): array
    {
        $inOrNot = ['in' => __('in', 'softminal-b2b-wholesale-for-woocommerce'), 'not_in' => __('not in', 'softminal-b2b-wholesale-for-woocommerce')];

        $items = [
            [
                'value'            => 'b2b_group',
                'label'            => __('Customer group', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'             => 'selections',
                'component'        => 'ajax_selector',
                'option_key'       => 'smb2b_groups',
                'is_multiple'      => true,
                'custom_operators' => $inOrNot,
                'help'             => __('Contacts whose customer is in (or not in) these pricing groups.', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
            [
                'value'            => 'b2b_approval_status',
                'label'            => __('Application status', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'             => 'selections',
                'options'          => [
                    Applicant::STATUS_PENDING  => __('Pending approval', 'softminal-b2b-wholesale-for-woocommerce'),
                    Applicant::STATUS_APPROVED => __('Approved', 'softminal-b2b-wholesale-for-woocommerce'),
                    Applicant::STATUS_REJECTED => __('Rejected', 'softminal-b2b-wholesale-for-woocommerce'),
                ],
                'is_multiple'      => true,
                'custom_operators' => $inOrNot,
            ],
        ];

        if (Tier::isPro()) {
            $items[] = [
                'value'            => 'b2b_company',
                'label'            => __('Company', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'             => 'selections',
                'component'        => 'ajax_selector',
                'option_key'       => 'smb2b_companies',
                'is_multiple'      => true,
                'custom_operators' => $inOrNot,
            ];
            $items[] = [
                'value'            => 'b2b_company_role',
                'label'            => __('Role in company', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'             => 'selections',
                'options'          => [
                    'admin'    => __('Company admin', 'softminal-b2b-wholesale-for-woocommerce'),
                    'approver' => __('Order approver', 'softminal-b2b-wholesale-for-woocommerce'),
                    'buyer'    => __('Buyer', 'softminal-b2b-wholesale-for-woocommerce'),
                ],
                'is_multiple'      => true,
                'custom_operators' => $inOrNot,
            ];
            $items[] = [
                'value' => 'b2b_credit_limit',
                'label' => __('Credit limit', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'  => 'numeric',
                'min'   => 0,
                'help'  => __('In store currency. Contacts whose company has a credit account.', 'softminal-b2b-wholesale-for-woocommerce'),
            ];
            $items[] = [
                'value' => 'b2b_net_terms_days',
                'label' => __('Payment terms (days)', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'  => 'numeric',
                'min'   => 0,
            ];
            $items[] = [
                'value'            => 'b2b_quote_status',
                'label'            => __('Has a quote with status', 'softminal-b2b-wholesale-for-woocommerce'),
                'type'             => 'selections',
                'options'          => [
                    'submitted' => __('Submitted', 'softminal-b2b-wholesale-for-woocommerce'),
                    'review'    => __('Under review', 'softminal-b2b-wholesale-for-woocommerce'),
                    'offered'   => __('Offered', 'softminal-b2b-wholesale-for-woocommerce'),
                    'accepted'  => __('Accepted', 'softminal-b2b-wholesale-for-woocommerce'),
                    'declined'  => __('Declined', 'softminal-b2b-wholesale-for-woocommerce'),
                    'expired'   => __('Expired', 'softminal-b2b-wholesale-for-woocommerce'),
                ],
                'is_multiple'      => true,
                'custom_operators' => $inOrNot,
            ];
        }

        /**
         * Filter the B2B segment/condition properties offered in FluentCRM.
         * Each added property must also be applied through
         * `smb2b_crm_segment_apply_{property}` or it fails closed.
         *
         * @param array<int, array<string, mixed>> $extra
         */
        $extra = (array) apply_filters('smb2b_crm_segment_options', []);

        return array_merge($items, array_values($extra));
    }

    // ------------------------------------------------------------- application

    /**
     * FluentCRM's query provider: constrain the subscriber query by each
     * filter in the group (AND).
     *
     * @param object                            $query   FluentCRM subscriber query builder (by reference)
     * @param array<int, array<string, mixed>>  $filters [['property', 'operator', 'value'], ...]
     */
    public static function apply(&$query, $filters): void
    {
        foreach ((array) $filters as $filter) {
            $property = (string) ($filter['property'] ?? '');
            $operator = (string) ($filter['operator'] ?? '');
            $value    = $filter['value'] ?? '';

            if ($value === '' || $value === null || $value === []) {
                continue; // an incomplete row constrains nothing, as FluentCRM's own do
            }

            $ids = self::userIdsFor($property, $operator, $value);

            if ($ids === null) {
                // Not ours, or not applied by its owner: fail closed.
                if (has_action('smb2b_crm_segment_apply_' . $property)) {
                    do_action_ref_array('smb2b_crm_segment_apply_' . $property, [&$query, $filter]);
                    continue;
                }

                $query->whereRaw('1 = 0');
                continue;
            }

            self::constrain($query, $ids, self::isNegated($operator));
        }
    }

    /**
     * Automation condition: does this one contact satisfy the B2B conditions?
     * Same provider, scoped to the contact — FluentCRM Pro calls this.
     *
     * @param mixed                            $result
     * @param array<int, array<string, mixed>> $conditions [['data_key', 'operator', 'data_value'], ...]
     * @param object                           $subscriber
     */
    public static function assess($result, $conditions, $subscriber)
    {
        $filters = [];

        foreach ((array) $conditions as $condition) {
            $filters[] = [
                'property' => (string) ($condition['data_key'] ?? ''),
                'operator' => (string) ($condition['operator'] ?? ''),
                'value'    => $condition['data_value'] ?? '',
            ];
        }

        if (!$filters || empty($subscriber->id)) {
            return $result;
        }

        $match = \FluentCrm\App\Models\Subscriber::where('id', (int) $subscriber->id)
            ->where(static function ($q) use ($filters) {
                self::apply($q, $filters); // the same handler FluentCRM's segment query reaches
            })
            ->first();

        return $match !== null;
    }

    /**
     * Narrow the query to (or away from) a set of users. Fails closed when
     * an inclusion has nobody to include.
     *
     * @param object $query
     * @param int[]  $ids
     */
    public static function constrain(&$query, array $ids, bool $negated): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($negated) {
            if ($ids) {
                $query->whereNotIn('user_id', $ids);
            }
            return;
        }

        if (!$ids) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->whereIn('user_id', $ids);
    }

    public static function isNegated(string $operator): bool
    {
        return in_array($operator, ['not_in', '!=', 'not_contains', 'not_exist'], true);
    }

    // ------------------------------------------------------------------ lookups

    /**
     * The user ids a core property matches, or null when the property is
     * not one core applies.
     *
     * @param mixed $value
     * @return int[]|null
     */
    private static function userIdsFor(string $property, string $operator, $value): ?array
    {
        global $wpdb;

        switch ($property) {
            case 'b2b_group':
                $groupIds = array_filter(array_map('intval', (array) $value));
                return $groupIds ? self::metaUsers(Group::USER_META_KEY, array_map('strval', $groupIds)) : [];

            case 'b2b_approval_status':
                $statuses = array_intersect(array_map('strval', (array) $value), [Applicant::STATUS_PENDING, Applicant::STATUS_APPROVED, Applicant::STATUS_REJECTED]);
                return $statuses ? self::metaUsers(Applicant::META_STATUS, array_values($statuses)) : [];

            case 'b2b_company':
                $companyIds = array_filter(array_map('intval', (array) $value));
                return $companyIds ? self::column(
                    'SELECT user_id FROM %i WHERE company_id IN (' . self::placeholders($companyIds, '%d') . ')',
                    array_merge([Install::tableName('company_users')], $companyIds)
                ) : [];

            case 'b2b_company_role':
                $roles = array_intersect(array_map('strval', (array) $value), ['admin', 'approver', 'buyer']);
                return $roles ? self::column(
                    'SELECT user_id FROM %i WHERE role IN (' . self::placeholders($roles, '%s') . ')',
                    array_merge([Install::tableName('company_users')], array_values($roles))
                ) : [];

            case 'b2b_credit_limit':
            case 'b2b_net_terms_days':
                $sqlOperator = self::numericOperator($operator);
                if ($sqlOperator === null || !is_scalar($value) || !is_numeric(trim((string) $value))) {
                    return []; // fail closed: an invalid threshold matches nobody
                }
                $column = $property === 'b2b_credit_limit' ? 'credit_limit' : 'terms_days';
                return self::column(
                    "SELECT m.user_id FROM %i m INNER JOIN %i a ON a.company_id = m.company_id WHERE a.{$column} {$sqlOperator} %f",
                    [Install::tableName('company_users'), Install::tableName('credit_accounts'), (float) $value]
                );

            case 'b2b_quote_status':
                $statuses = array_intersect(array_map('strval', (array) $value), ['draft', 'submitted', 'review', 'offered', 'accepted', 'declined', 'expired']);
                return $statuses ? self::column(
                    'SELECT DISTINCT user_id FROM %i WHERE status IN (' . self::placeholders($statuses, '%s') . ')',
                    array_merge([Install::tableName('quotes')], array_values($statuses))
                ) : [];
        }

        return null;
    }

    /**
     * Numeric filters compare the column; `!=` is applied as the negation of
     * `=` by constrain(), so both map to equality here.
     */
    private static function numericOperator(string $operator): ?string
    {
        switch ($operator) {
            case '=':
            case '!=':
                return '=';
            case '>':
            case '<':
            case '>=':
            case '<=':
                return $operator;
        }

        return null;
    }

    /**
     * @param string[] $values
     * @return int[]
     */
    private static function metaUsers(string $metaKey, array $values): array
    {
        global $wpdb;

        return self::column(
            'SELECT user_id FROM %i WHERE meta_key = %s AND meta_value IN (' . self::placeholders($values, '%s') . ')',
            array_merge([$wpdb->usermeta, $metaKey], $values)
        );
    }

    /**
     * @param array<int, mixed> $args
     * @return int[]
     */
    private static function column(string $sql, array $args): array
    {
        global $wpdb;

        // $sql is always a literal built in this class from whitelisted columns,
        // operators and placeholders; every value goes through prepare().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ids = $wpdb->get_col($wpdb->prepare($sql, $args));

        return array_map('intval', (array) $ids);
    }

    /**
     * @param array<int, mixed> $values
     */
    private static function placeholders(array $values, string $placeholder): string
    {
        return implode(', ', array_fill(0, count($values), $placeholder));
    }
}
