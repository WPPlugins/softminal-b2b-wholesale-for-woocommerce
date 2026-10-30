<?php

namespace SoftminalB2B\Abilities\Store;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\Secrets;
use SoftminalB2B\Services\Settings;

class GetSettings extends Ability
{
    public function name(): string
    {
        return 'get-settings';
    }

    public function label(): string
    {
        return __('Read B2B settings', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Reads the B2B Suite settings — price visibility for guests, registration and approval, how prices are shown, the bulk order form, invoices and integrations — each with its type. Secrets such as CAPTCHA keys are never included. Pass keys to read only some.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'keys' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 100],
        ]);
    }

    public function outputSchema(): array
    {
        return [
            'type'                 => 'object',
            'additionalProperties' => [
                'type'       => 'object',
                'properties' => [
                    'value' => ['type' => ['string', 'integer', 'boolean']],
                    'type'  => ['type' => 'string'],
                ],
            ],
        ];
    }

    protected function execute(array $input)
    {
        $wanted   = array_map('strval', (array) ($input['keys'] ?? []));
        $settings = [];

        foreach (Settings::editable() as $key => $type) {
            if (Secrets::isSecret($key) || ($wanted && !in_array($key, $wanted, true))) {
                continue;
            }

            $settings[$key] = ['value' => Settings::typed($key, $type), 'type' => $type];
        }

        return $settings;
    }
}
