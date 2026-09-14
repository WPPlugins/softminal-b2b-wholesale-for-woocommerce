<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/** Single-line free text — the default field type. */
class TextField extends AbstractField
{
    public function type(): string
    {
        return 'text';
    }
}
