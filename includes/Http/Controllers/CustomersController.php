<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;

/**
 * The trade-customer roster: everyone assigned to a B2B group, however they got
 * there (approved through registration, or assigned by hand). Distinct from
 * Applications, which is the approval queue, and from a group's own member list,
 * which is scoped to one group.
 */
class CustomersController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        $page    = max(1, (int) $request->get_param('page'));
        $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));
        $search  = sanitize_text_field((string) $request->get_param('search'));
        $groupId = (int) $request->get_param('group_id');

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

        if ($search !== '') {
            $args['search']         = '*' . $search . '*';
            $args['search_columns'] = ['user_login', 'user_email', 'display_name'];
        }

        $query = new \WP_User_Query($args);

        return $this->success([
            'customers' => array_map([$this, 'present'], $query->get_results()),
            'total'     => (int) $query->get_total(),
            'page'      => $page,
            'per_page'  => $perPage,
            'groups'    => $this->groupOptions(),
        ]);
    }

    /**
     * Move a customer to a different group (or to none — retail). This is the
     * one write the roster needs; it reuses the same assignment the approval
     * flow uses, so pricing recalculates identically.
     */
    public function updateGroup(\WP_REST_Request $request, $params = [])
    {
        $userId = (int) ($params['id'] ?? 0);

        if (!get_userdata($userId)) {
            return $this->notFound(__('That customer no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $groupId = $request->get_param('group_id');
        $groupId = ($groupId === null || $groupId === '' || (int) $groupId === 0) ? null : (int) $groupId;

        if ($groupId !== null && !Group::find($groupId)) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        Group::assignUser($userId, $groupId);

        return $this->success(
            ['customer' => $this->present(get_userdata($userId))],
            $groupId === null
                ? __('Customer moved to retail pricing.', 'softminal-b2b-wholesale-for-woocommerce')
                : __('Customer group updated.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    /**
     * @return array<int, array{id:int, name:string}>
     */
    private function groupOptions(): array
    {
        $options = [];

        foreach (Group::all() as $group) {
            $options[] = ['id' => (int) $group->id, 'name' => (string) $group->name];
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\WP_User $user): array
    {
        $id      = (int) $user->ID;
        $groupId = (int) get_user_meta($id, Group::USER_META_KEY, true);
        $group   = $groupId ? Group::find($groupId) : null;
        $business = Applicant::business($id);

        return [
            'id'             => $id,
            'name'           => $user->display_name ?: $user->user_login,
            'email'          => $user->user_email,
            'company'        => (string) ($business['company_name'] ?? ''),
            'group_id'       => $groupId ?: null,
            'group_name'     => $group ? $group->name : null,
            'orders'         => $this->orderCount($id),
            'total_spent'    => $this->totalSpent($id),
            'since'          => get_userdata($id) ? mysql2date('Y-m-d', $user->user_registered) : '',
            'preview_url'    => \SoftminalB2B\Storefront\ViewAsCustomer::previewUrl($id),
        ];
    }

    private function orderCount(int $userId): int
    {
        return function_exists('wc_get_customer_order_count') ? (int) wc_get_customer_order_count($userId) : 0;
    }

    /**
     * Lifetime spend as a plain-text money string in the store currency (Woo's
     * markup stripped so the SPA can drop it straight into a table cell).
     */
    private function totalSpent(int $userId): string
    {
        if (!function_exists('wc_get_customer_total_spent') || !function_exists('wc_price')) {
            return '';
        }

        $spent = (float) wc_get_customer_total_spent($userId);

        return html_entity_decode(wp_strip_all_tags(wc_price($spent)), ENT_QUOTES, 'UTF-8');
    }
}
