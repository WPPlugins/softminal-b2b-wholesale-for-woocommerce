<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A calendar date, stored as an ISO `Y-m-d` string. */
class DateField extends AbstractField
{
    public function type(): string
    {
        return 'date';
    }

    protected function inputType(): string
    {
        return 'date';
    }

    public function sanitize($raw, array $field)
    {
        $raw = trim(wp_unslash((string) $raw));

        if ($raw === '') {
            return '';
        }

        $time = strtotime($raw);

        return $time ? gmdate('Y-m-d', $time) : '';
    }
}
