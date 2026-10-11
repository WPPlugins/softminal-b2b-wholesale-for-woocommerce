<?php

namespace SoftminalB2B\Integrations\FluentCRM\Triggers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\FluentCRM\Support\BaseB2BTrigger;

class RegistrationRejected extends BaseB2BTrigger
{
    protected function event(): string
    {
        return 'registration_rejected';
    }

    protected function label(): string
    {
        return __('B2B application rejected', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function description(): string
    {
        return __('Starts when an application is declined — a polite follow-up, or a retail win-back.', 'softminal-b2b-wholesale-for-woocommerce');
    }
}
