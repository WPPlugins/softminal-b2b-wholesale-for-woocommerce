<?php

namespace SoftminalB2B\Customers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;

/**
 * The trade-customer roster: everyone assigned to a B2B group. Shared by the
 * Customers REST API and the AI Connect customer abilities, so the query,
 * the order stats and the row shape exist once.
 */
class Directory
{
    /**
     * One page of B2B customers (users carrying a group assignment), newest
     * first, optionally in one group and searched by login, email or name.
     *
     * $exactIdentifiers limits email and login to whole-value matches (only the
     * display name is searched by part). AI Connect uses it while customer-data
     * sharing is off: a part-match on email would let a caller rebuild each
     * address one character at a time from which ids come back.
     */
    public static function search(int $page, int $perPage, string $search = '', int $groupId = 0, bool $exactIdentifiers = false): \WP_User_Query
    {
        // B2B customers are exactly the users carrying a group assignment.
        $meta = $groupId > 0
            ? [['key' => Group::USER_META_KEY, 'value' => (string) $groupId]]
            : [['key' => Group::USER_META_KEY, 'compare' => 'EXISTS']];

        $args = [
            'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            'number'     => $perPage,
            'paged'      => $page,
            'orderby'    => 'registered',
            'order'      => 'DESC',
        ];

        if ($search !== '' && $exactIdentifiers) {
            $byIdentifier = get_user_by('email', $search) ?: get_user_by('login', $search);

            if ($byIdentifier) {
                $args['include'] = [(int) $byIdentifier->ID];
            } else {
                $args['search']         = '*' . $search . '*';
                $args['search_columns'] = ['display_name'];
            }
        } elseif ($search !== '') {
            $args['search']         = '*' . $search . '*';
            $args['search_columns'] = ['user_login', 'user_email', 'display_name'];
        }

        return new \WP_User_Query($args);
    }

    /**
     * @param array<int, array{orders:int, total_spent:string}> $stats keyed by user id
     * @param array<int, string>|null $groupNames group id => name for the page;
     *        null (the single-row updateGroup path) falls back to Group::find().
     * @return array<string, mixed>
     */
    public static function present(\WP_User $user, array $stats, ?array $groupNames = null): array
    {
        $id      = (int) $user->ID;
        $groupId = (int) get_user_meta($id, Group::USER_META_KEY, true);

        if (!$groupId) {
            $groupName = null;
        } elseif ($groupNames !== null) {
            $groupName = $groupNames[$groupId] ?? null;
        } else {
            $group     = Group::find($groupId);
            $groupName = $group ? $group->name : null;
        }

        $business = Applicant::business($id);
        $stat     = $stats[$id] ?? ['orders' => 0, 'total_spent' => ''];

        return [
            'id'             => $id,
            'name'           => $user->display_name ?: $user->user_login,
            'email'          => $user->user_email,
            'company'        => (string) ($business['company_name'] ?? ''),
            'group_id'       => $groupId ?: null,
            'group_name'     => $groupName,
            'orders'         => $stat['orders'],
            'total_spent'    => $stat['total_spent'],
            'since'          => mysql2date('Y-m-d', $user->user_registered),
            'preview_url'    => \SoftminalB2B\Storefront\ViewAsCustomer::previewUrl($id),
        ];
    }

    /**
     * Order count and lifetime spend for a set of customers in a single
     * `wc_get_orders()` call (HPOS-safe), rather than two per-customer Woo calls
     * that recompute from scratch on a cold cache. Orders = every real order the
     * customer placed; spend = the total of their paid orders, matching Woo's
     * own `wc_get_customer_total_spent()` semantics.
     *
     * @param array<int, int> $userIds
     * @return array<int, array{orders:int, total_spent:string}>
     */
    public static function orderStats(array $userIds): array
    {
        // Aggregating a page of customers' orders means hydrating every order they
        // ever placed; a customer with thousands makes this the slow part of the
        // roster load. Cache the presented result per (sorted) id set for a short
        // window — new orders show up within minutes, which is fine for a stats
        // column, and repeat loads / re-sorts of the same page are then free.
        $cacheIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($cacheIds);
        $cacheKey = 'smb2b_cust_stats_' . md5(implode(',', $cacheIds));

        if (!empty($cacheIds)) {
            $cached = get_transient($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $totals = [];
        foreach ($userIds as $uid) {
            $totals[(int) $uid] = ['orders' => 0, 'spent' => 0.0];
        }

        if (!empty($userIds) && function_exists('wc_get_orders')) {
            $paidStatuses = function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : ['processing', 'completed'];

            $orders = wc_get_orders([
                'customer_id' => array_map('intval', array_values($userIds)),
                'type'        => 'shop_order',
                'status'      => array_keys(wc_get_order_statuses()),
                'limit'       => -1,
                'return'      => 'objects',
            ]);

            foreach ($orders as $order) {
                $cid = (int) $order->get_customer_id();
                if (!isset($totals[$cid])) {
                    continue;
                }
                $totals[$cid]['orders']++;
                if (in_array($order->get_status(), $paidStatuses, true)) {
                    $totals[$cid]['spent'] += (float) $order->get_total();
                }
            }
        }

        $canPrice = function_exists('wc_price');
        $out      = [];
        foreach ($totals as $id => $t) {
            $out[$id] = [
                'orders'      => (int) $t['orders'],
                'total_spent' => $canPrice
                    ? html_entity_decode(wp_strip_all_tags(wc_price($t['spent'])), ENT_QUOTES, 'UTF-8')
                    : '',
            ];
        }

        if (!empty($cacheIds)) {
            set_transient($cacheKey, $out, 5 * MINUTE_IN_SECONDS);
        }

        return $out;
    }
}
