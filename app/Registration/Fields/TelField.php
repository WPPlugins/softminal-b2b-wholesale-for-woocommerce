<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** Telephone number. Sanitized as plain text; format is locale-dependent. */
class TelField extends AbstractField
{
    public function type(): string
    {
        return 'tel';
    }

    protected function inputType(): string
    {
        return 'tel';
    }
}
