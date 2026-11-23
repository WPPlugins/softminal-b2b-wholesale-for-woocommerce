<?php

namespace SoftminalB2B\Abilities\Customers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Gate;
use SoftminalB2B\Abilities\Concerns\PresentsCustomers;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Customers\Directory;
use SoftminalB2B\Models\Group;

class FindCustomers extends Ability
{
    use PresentsCustomers;

    public function name(): string
    {
        return 'find-customers';
    }

    public function label(): string
    {
        return __('Find B2B customers', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Searches the B2B customers (everyone assigned to a customer group) by name, email or login, optionally within one group. Returns ids, display names, group, company, order count and spend. Email addresses are only returned when the store has turned on customer-data sharing; without it, emails and logins only match in full, and searching one only tells you whether that address belongs to a customer.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'query'    => ['type' => 'string', 'maxLength' => 100, 'description' => 'Part of a name, email or login.'],
            'group_id' => Schema::id('Only customers in this group.'),
        ] + Schema::paginationInput());
    }

    public function outputSchema(): array
    {
        return Schema::listOutput(self::customerSchema());
    }

    protected function execute(array $input)
    {
        $page    = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(Schema::MAX_PER_PAGE, max(1, (int) ($input['per_page'] ?? 20)));

        // Without customer-data sharing, email and login only match whole.
        $query = Directory::search($page, $perPage, sanitize_text_field((string) ($input['query'] ?? '')), (int) ($input['group_id'] ?? 0), !Gate::piiEnabled());
        $users = $query->get_results();
        $stats = Directory::orderStats(array_map(static fn (\WP_User $u) => (int) $u->ID, $users));

        $groupNames = [];
        foreach (Group::all() as $group) {
            $groupNames[(int) $group->id] = (string) $group->name;
        }

        return [
            'items'    => array_map(fn (\WP_User $u) => $this->customerRow($u, $stats, $groupNames), $users),
            'total'    => (int) $query->get_total(),
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }
}
