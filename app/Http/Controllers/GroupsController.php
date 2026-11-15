<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Support\Tier;
use SoftminalB2B\Support\Trash;

class GroupsController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        if ($request->get_param('trashed')) {
            return $this->trashed();
        }

        // Member counts + a small preview of members per group in one grouped
        // query, and rule counts in another — rather than a WP_User_Query and a
        // COUNT per group (2N queries for N groups).
        $memberData = Group::memberSummary();
        $ruleCounts = PriceRule::countsByGroup();

        // Load every group's preview customers in a single WP_User_Query.
        $previewIds = [];
        foreach ($memberData as $data) {
            $previewIds = array_merge($previewIds, $data['ids']);
        }
        $users = Group::usersByIds($previewIds);

        $groups = [];

        foreach (Group::all() as $group) {
            $groups[] = $this->present($group, $memberData, $ruleCounts, $users);
        }

        return $this->success([
            'groups'      => $groups,
            'tier'        => Tier::toArray(),
            'trash_count' => Group::query()->onlyTrashed()->count(),
        ]);
    }

    /**
     * The Trash: what each group took with it, and when it will be purged.
     */
    private function trashed()
    {
        $groups = [];

        foreach (Group::query()->onlyTrashed()->orderBy('deleted_at', 'DESC')->get() as $group) {
            $settings = is_array($group->settings) ? $group->settings : [];

            $groups[] = [
                'id'           => (int) $group->id,
                'name'         => $group->name,
                'slug'         => (string) ($settings[Group::TRASHED_SLUG] ?? $group->slug),
                'member_count' => count((array) ($settings[Group::TRASHED_MEMBERS] ?? [])),
                'rule_count'   => count((array) ($settings[Group::TRASHED_RULES] ?? [])),
                'trashed_at'   => $group->deleted_at,
                'purges_at'    => Trash::purgesAt($group->deleted_at),
            ];
        }

        return $this->success([
            'groups'         => $groups,
            'retention_days' => Trash::retentionDays(),
        ]);
    }

    public function show(\WP_REST_Request $request, $params = [])
    {
        $group = Group::find((int) ($params['id'] ?? 0));

        if (!$group) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return $this->success(['group' => $this->present($group)]);
    }

    public function store(\WP_REST_Request $request, $params = [])
    {
        if (!Tier::canCreateGroup()) {
            return $this->error(Tier::groupLimitMessage(), 403);
        }

        $name = sanitize_text_field((string) $request->get_param('name'));

        if ($name === '') {
            return $this->error(__('Give the group a name your team will recognise, like "Wholesale".', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        $group = Group::create([
            'name'     => $name,
            'slug'     => Group::uniqueSlug($name),
            'settings' => $this->sanitizeSettings((array) $request->get_param('settings')),
        ]);

        return $this->success(
            ['group' => $this->present($group)],
            __('Group created.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $id    = (int) ($params['id'] ?? 0);
        $group = Group::find($id);

        if (!$group) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $attributes = [];

        if ($request->get_param('name') !== null) {
            $name = sanitize_text_field((string) $request->get_param('name'));

            if ($name === '') {
                return $this->error(__('The group still needs a name.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
            }

            $attributes['name'] = $name;
            $attributes['slug'] = Group::uniqueSlug($name, $id);
        }

        if ($request->get_param('settings') !== null) {
            // Merge over what's stored: a client that doesn't know a setting
            // (an older screen, an integration) must not wipe it.
            $existing = Group::find($id);
            $stored   = $existing && is_array($existing->settings) ? $existing->settings : [];
            $attributes['settings'] = array_merge($stored, $this->sanitizeSettings((array) $request->get_param('settings')));
        }

        Group::update($id, $attributes);

        return $this->success(
            ['group' => $this->present(Group::find($id))],
            __('Group saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    /**
     * Deleting a group must not silently strand its members on B2B pricing or
     * leave orphaned rules behind — both are cleaned up here and the merchant
     * is told exactly what happened.
     */
    public function destroy(\WP_REST_Request $request, $params = [])
    {
        $group = Group::find((int) ($params['id'] ?? 0));

        if (!$group) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $result = $group->trash();

        if ($result === null) {
            return $this->error(__('The group could not be moved to the Trash. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        return $this->success(
            [
                'removed_members' => $result['members'],
                'removed_rules'   => $result['rules'],
            ],
            sprintf(
                /* translators: 1: number of customers, 2: number of price rules */
                __('Group moved to the Trash. %1$d customers moved back to retail pricing and %2$d price rules went with it. Restore the group to undo both.', 'softminal-b2b-wholesale-for-woocommerce'),
                $result['members'],
                $result['rules']
            )
        );
    }

    public function restore(\WP_REST_Request $request, $params = [])
    {
        $group = Group::findWithTrashed((int) ($params['id'] ?? 0));

        if (!$group || !$group->trashed()) {
            return $this->notFound(__('That group is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $result = $group->restoreGroup();

        if ($result === null) {
            return $this->error(__('The group could not be restored. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        $message = sprintf(
            /* translators: 1: number of customers, 2: number of price rules */
            __('Group restored with %1$d customers and %2$d price rules.', 'softminal-b2b-wholesale-for-woocommerce'),
            $result['members'],
            $result['rules']
        );

        if (!$result['slug_restored']) {
            $message .= ' ' . __('Another group now uses its old slug, so it has a new one.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return $this->success(
            [
                'group'            => $this->present(Group::find((int) $group->id)),
                'restored_members' => $result['members'],
                'restored_rules'   => $result['rules'],
                'slug_restored'    => $result['slug_restored'],
            ],
            $message
        );
    }

    /**
     * Permanently delete a group that is already in the Trash, with its rules.
     */
    public function forceDestroy(\WP_REST_Request $request, $params = [])
    {
        $group = Group::findWithTrashed((int) ($params['id'] ?? 0));

        if (!$group || !$group->trashed()) {
            return $this->notFound(__('That group is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!$group->forceDelete()) {
            return $this->error(__('The group could not be deleted. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        return $this->success(null, __('Group deleted permanently.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * Customers in a group, paginated — a wholesale group can hold thousands.
     */
    public function members(\WP_REST_Request $request, $params = [])
    {
        $id      = (int) ($params['id'] ?? 0);
        $page    = max(1, (int) $request->get_param('page'));
        $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));
        $search  = sanitize_text_field((string) $request->get_param('search'));

        $result = Group::members($id, [
            'page'     => $page,
            'per_page' => $perPage,
            'search'   => $search,
        ]);

        return $this->success([
            'members'  => array_map([$this, 'presentUser'], $result['users']),
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    /**
     * Assign or unassign customers. Accepts a list so bulk moves are one call
     * rather than one request per customer.
     */
    public function assign(\WP_REST_Request $request, $params = [])
    {
        $groupId = (int) ($params['id'] ?? 0);

        if ($groupId > 0 && !Group::find($groupId)) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $userIds = array_filter(array_map('absint', (array) $request->get_param('user_ids')));

        if (empty($userIds)) {
            return $this->error(__('Choose at least one customer to move.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        $assigned = 0;

        foreach ($userIds as $userId) {
            if (!get_userdata($userId)) {
                continue;
            }

            if (Group::assignUser($userId, $groupId > 0 ? $groupId : null)) {
                $assigned++;
            }
        }

        return $this->success(
            ['assigned' => $assigned],
            $groupId > 0
                ? sprintf(
                    /* translators: %d: number of customers */
                    _n('%d customer moved into this group.', '%d customers moved into this group.', $assigned, 'softminal-b2b-wholesale-for-woocommerce'),
                    $assigned
                )
                : sprintf(
                    /* translators: %d: number of customers */
                    _n('%d customer moved back to retail pricing.', '%d customers moved back to retail pricing.', $assigned, 'softminal-b2b-wholesale-for-woocommerce'),
                    $assigned
                )
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function sanitizeSettings(array $settings): array
    {
        $clean = [
            'disallow_coupons' => !empty($settings['disallow_coupons']),
            'description'      => sanitize_text_field((string) ($settings['description'] ?? '')),
        ];

        // Per-group display (G5); only written when sent. '' = use the store's.
        if (array_key_exists('tax_display', $settings)) {
            $mode = sanitize_key((string) $settings['tax_display']);
            $clean['tax_display'] = in_array($mode, ['incl', 'excl'], true) ? $mode : '';
        }

        if (array_key_exists('price_suffix', $settings)) {
            $clean['price_suffix'] = substr(sanitize_text_field((string) $settings['price_suffix']), 0, 60);
        }

        return $clean;
    }

    /**
     * When $memberCounts / $ruleCounts are supplied (the list endpoint), counts
     * are read from those pre-computed maps; otherwise a single group is counted
     * with one query each. Either way the group's row is never materialised just
     * to be counted.
     *
     * @param array<int, array{total: int, ids: array<int, int>}>|null $memberData group id => [total, ids]
     * @param array<int, int>|null                                     $ruleCounts group id => rule count
     * @param array<int, \WP_User>|null                                $users      preloaded preview users, keyed by id
     * @return array<string, mixed>
     */
    private function present(Group $group, ?array $memberData = null, ?array $ruleCounts = null, ?array $users = null): array
    {
        $id = (int) $group->id;

        if ($memberData !== null) {
            $entry         = $memberData[$id] ?? ['total' => 0, 'ids' => []];
            $memberCount   = $entry['total'];
            $memberPreview = [];

            foreach ($entry['ids'] as $userId) {
                if (isset($users[$userId])) {
                    $memberPreview[] = $this->presentPreviewUser($users[$userId]);
                }
            }
        } else {
            $memberCount   = Group::memberCount($id);
            $memberPreview = array_map([$this, 'presentPreviewUser'], Group::previewMembers($id));
        }

        $ruleCount = $ruleCounts !== null
            ? ($ruleCounts[$id] ?? 0)
            : PriceRule::where('group_id', $id)->count();

        return [
            'id'             => $id,
            'name'           => $group->name,
            'slug'           => $group->slug,
            'settings'       => is_array($group->settings) ? $group->settings : [],
            'member_count'   => $memberCount,
            'member_preview' => $memberPreview,
            'rule_count'     => $ruleCount,
            'created_at'     => $group->created_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentUser(\WP_User $user): array
    {
        return [
            'id'    => (int) $user->ID,
            'name'  => $user->display_name,
            'email' => $user->user_email,
        ];
    }

    /**
     * A lightweight member shape for the avatar preview: just what the stack
     * needs to draw an initialled circle (no email — that stays in the modal).
     *
     * @return array<string, mixed>
     */
    private function presentPreviewUser(\WP_User $user): array
    {
        return [
            'id'       => (int) $user->ID,
            'name'     => $user->display_name,
            'initials' => $this->initials($user->display_name),
        ];
    }

    /**
     * One or two uppercase letters for an avatar: first + last word initials,
     * falling back to a single letter for one-word names and "?" for empties.
     */
    private function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));

        if (empty($parts)) {
            return '?';
        }

        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 1));
        }

        return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[count($parts) - 1], 0, 1));
    }
}
