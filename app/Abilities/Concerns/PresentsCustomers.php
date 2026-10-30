<?php

namespace SoftminalB2B\Abilities\Concerns;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Customers\Directory;
use SoftminalB2B\Registration\Applicant;

/**
 * The customer row abilities return. With PII mode off (the default) the
 * assistant gets enough to act — id, display name, group, approval status,
 * company, order counts and spend — but no email (Decision 6). Admin-only
 * URLs are never returned.
 */
trait PresentsCustomers
{
    /**
     * @param array<int, array{orders: int, total_spent: string}> $stats
     * @param array<int, string>|null                              $groupNames
     * @return array<string, mixed>
     */
    protected function customerRow(\WP_User $user, array $stats, ?array $groupNames = null): array
    {
        $row = Directory::present($user, $stats, $groupNames);
        unset($row['preview_url']);

        $row['status'] = Applicant::statusOf((int) $user->ID);

        if (!$this->pii()) {
            unset($row['email']);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function customerSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'          => ['type' => 'integer'],
                'name'        => ['type' => 'string'],
                'email'       => ['type' => 'string', 'description' => 'Only while PII mode is on.'],
                'company'     => ['type' => 'string'],
                'group_id'    => ['type' => ['integer', 'null']],
                'group_name'  => ['type' => ['string', 'null']],
                'status'      => ['type' => ['string', 'null'], 'description' => 'Registration status: pending, approved, rejected, or null for customers added by hand.'],
                'orders'      => ['type' => 'integer'],
                'total_spent' => ['type' => 'string'],
                'since'       => ['type' => 'string'],
            ],
        ];
    }
}
