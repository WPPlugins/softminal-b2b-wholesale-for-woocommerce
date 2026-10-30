<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Customers\Directory;
use SoftminalB2B\Models\Group;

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

        $query   = Directory::search($page, $perPage, $search, $groupId);
        $users   = $query->get_results();
        $userIds = array_map(static fn (\WP_User $u) => (int) $u->ID, $users);

        $stats = Directory::orderStats($userIds);

        // Load the groups once for the page: the same list drives the filter
        // dropdown and resolves each row's group name in present(), instead of a
        // Group::find() per row.
        $groups     = Group::all();
        $groupNames = [];
        $options    = [];

        foreach ($groups as $group) {
            $groupNames[(int) $group->id] = (string) $group->name;
            $options[]                    = ['id' => (int) $group->id, 'name' => (string) $group->name];
        }

        return $this->success([
            'customers' => array_map(fn (\WP_User $u) => Directory::present($u, $stats, $groupNames), $users),
            'total'     => (int) $query->get_total(),
            'page'      => $page,
            'per_page'  => $perPage,
            'groups'    => $options,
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

        // Distinguish an intentional "move to retail" (null / '' / '0' / 0) from
        // a malformed value: a non-numeric group_id like "abc" casts to 0 and
        // would otherwise silently unassign the customer instead of erroring.
        $raw = $request->get_param('group_id');

        if ($raw === null || $raw === '' || $raw === '0' || $raw === 0) {
            $groupId = null;
        } elseif (is_numeric($raw) && (int) $raw > 0) {
            $groupId = (int) $raw;
        } else {
            return $this->error(__('That is not a valid customer group.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        if ($groupId !== null && !Group::find($groupId)) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        Group::assignUser($userId, $groupId);

        return $this->success(
            ['customer' => Directory::present(get_userdata($userId), Directory::orderStats([$userId]))],
            $groupId === null
                ? __('Customer moved to retail pricing.', 'softminal-b2b-wholesale-for-woocommerce')
                : __('Customer group updated.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

}
