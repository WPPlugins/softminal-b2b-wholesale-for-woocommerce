<?php

namespace SoftminalB2B\Integrations\FluentCRM\Triggers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\FluentCRM\Support\BaseB2BTrigger;

class RegistrationSubmitted extends BaseB2BTrigger
{
    protected function event(): string
    {
        return 'registration_submitted';
    }

    protected function label(): string
    {
        return __('B2B application submitted', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function description(): string
    {
        return __('Starts when a customer submits the B2B registration form and is waiting for approval — nurture them while they wait.', 'softminal-b2b-wholesale-for-woocommerce');
    }
}
