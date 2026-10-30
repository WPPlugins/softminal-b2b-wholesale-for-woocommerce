<?php

namespace SoftminalB2B\Abilities\Customers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Concerns\PresentsCustomers;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Customers\Directory;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;

class GetCustomer extends Ability
{
    use PresentsCustomers;

    public function name(): string
    {
        return 'get-customer';
    }

    public function label(): string
    {
        return __('Get a B2B customer', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('One B2B customer or applicant by user id or email: group, registration status, company, order count and spend. Registration form answers (business details) are only included when the store has turned on customer-data sharing. Only customers and applicants can be looked up — not staff accounts.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'user_id' => Schema::id('The customer\'s user id.'),
            'email'   => ['type' => 'string', 'format' => 'email', 'description' => 'Look the customer up by email instead.'],
        ]);
    }

    public function outputSchema(): array
    {
        $schema = self::customerSchema();
        $schema['properties']['business'] = ['type' => 'object', 'description' => 'Registration answers; only while PII mode is on.'];

        return $schema;
    }

    protected function execute(array $input)
    {
        $user = !empty($input['user_id'])
            ? get_userdata((int) $input['user_id'])
            : (!empty($input['email']) ? get_user_by('email', sanitize_email((string) $input['email'])) : false);

        $notFound = __('No B2B customer or applicant matches that.', 'softminal-b2b-wholesale-for-woocommerce');

        if (!$user) {
            return $this->notFound($notFound);
        }

        // Customers and applicants only: a staff account is not a customer,
        // and its email must not be confirmable through here.
        $isB2b = (int) get_user_meta($user->ID, Group::USER_META_KEY, true) > 0 || Applicant::statusOf((int) $user->ID) !== null;

        if (!$isB2b || user_can($user, 'edit_posts')) {
            return $this->notFound($notFound);
        }

        $row = $this->customerRow($user, Directory::orderStats([(int) $user->ID]));

        if ($this->pii()) {
            // File fields are stored paths; never hand those out.
            $row['business'] = array_filter(
                Applicant::business((int) $user->ID),
                static fn ($value) => !(is_array($value) && isset($value[0]['path']))
            );
        }

        return $row;
    }
}
