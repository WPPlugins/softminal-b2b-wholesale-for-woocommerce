<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Base for layout-only types (heading, paragraph, divider). They carry no value:
 * never sanitized, never validated, and excluded from the business-fields map.
 */
abstract class PresentationalField extends AbstractField
{
    public function isInput(): bool
    {
        return false;
    }

    public function sanitize($raw, array $field)
    {
        return '';
    }

    public function validate($value, array $field): ?string
    {
        return null;
    }
}
