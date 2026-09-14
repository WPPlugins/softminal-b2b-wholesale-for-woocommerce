<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** A horizontal rule between sections — layout only, no value. */
class DividerField extends PresentationalField
{
    public function type(): string
    {
        return 'divider';
    }

    public function render(array $field, $value = ''): string
    {
        return '<hr class="smb2b-register__divider" />';
    }
}
