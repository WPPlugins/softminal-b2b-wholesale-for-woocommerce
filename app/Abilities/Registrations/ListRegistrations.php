<?php

namespace SoftminalB2B\Abilities\Registrations;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Registration\RegistrationPresenter;

class ListRegistrations extends Ability
{
    public function name(): string
    {
        return 'list-registrations';
    }

    public function label(): string
    {
        return __('List trade registrations', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Lists trade-account applications by status — pending (waiting for approval, the default), approved or rejected — newest first, with when they applied, the decision date and the group they are in. Email addresses and registration form answers are only included when the store has turned on customer-data sharing.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'status' => [
                'type'    => 'string',
                'enum'    => [Applicant::STATUS_PENDING, Applicant::STATUS_APPROVED, Applicant::STATUS_REJECTED],
                'default' => Applicant::STATUS_PENDING,
            ],
        ] + Schema::paginationInput());
    }

    public function outputSchema(): array
    {
        return Schema::listOutput([
            'type'       => 'object',
            'properties' => [
                'id'         => ['type' => 'integer'],
                'name'       => ['type' => 'string'],
                'status'     => ['type' => ['string', 'null']],
                'applied_at' => ['type' => 'string'],
                'decided_at' => ['type' => 'string'],
                'reason'     => ['type' => 'string'],
                'group_id'   => ['type' => ['integer', 'null']],
                'group_name' => ['type' => ['string', 'null']],
                'email'      => ['type' => 'string', 'description' => 'Only while PII mode is on.'],
                'business'   => ['type' => 'object', 'description' => 'Only while PII mode is on.'],
            ],
        ]);
    }

    protected function execute(array $input)
    {
        $status  = (string) ($input['status'] ?? Applicant::STATUS_PENDING);
        $page    = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(Schema::MAX_PER_PAGE, max(1, (int) ($input['per_page'] ?? 20)));
        $query   = Applicant::search($status, $page, $perPage);

        $items = array_map(function (array $row) {
            // Form answers come back as plain values only — never the file
            // download references the admin screen uses.
            unset($row['business_items']);

            if (!$this->pii()) {
                unset($row['email'], $row['business']);
            } else {
                // Uploaded files are never handed out (the presenter has already
                // dropped their stored path, so match on what remains).
                $row['business'] = array_filter(
                    (array) $row['business'],
                    static fn ($value) => !(is_array($value) && is_array($value[0] ?? null) && (isset($value[0]['path']) || isset($value[0]['mime'])))
                );
            }

            return $row;
        }, RegistrationPresenter::presentPage($query->get_results()));

        return [
            'items'    => $items,
            'total'    => (int) $query->get_total(),
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }
}
