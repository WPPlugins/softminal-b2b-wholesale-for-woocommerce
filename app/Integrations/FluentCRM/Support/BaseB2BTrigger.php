<?php

namespace SoftminalB2B\Integrations\FluentCRM\Support;

if (!defined('ABSPATH')) {
    exit;
}

use FluentCrm\App\Services\Funnel\BaseTrigger;
use FluentCrm\App\Services\Funnel\FunnelHelper;
use FluentCrm\App\Services\Funnel\FunnelProcessor;
use SoftminalB2B\Integrations\FluentCRM\Events;

/**
 * What every B2B automation trigger shares: it listens to one normalised
 * `smb2b_crm_{event}` action with a single payload argument, offers the
 * standard "if the contact exists" and "restart for the same contact"
 * conditions, and starts the funnel for the payload's customer. Subclasses
 * (core's and Pro's) name the event, label it, and add their own condition
 * fields and the matches() rule that reads them.
 *
 * Only ever instantiated from the bridge's boot (FluentCRM present).
 */
abstract class BaseB2BTrigger extends BaseTrigger
{
    public const CATEGORY = 'B2B Suite';

    /** The stacked-cartons mark, as FluentCRM's trigger picker wants it. */
    public const ICON = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="#6D5EF5"><rect x="2.5" y="13" width="8" height="8" rx="1.8"/><rect x="13.5" y="13" width="8" height="8" rx="1.8"/><rect x="8" y="3.5" width="8" height="8" rx="1.8"/></svg>';

    public function __construct()
    {
        $this->triggerName  = Events::PREFIX . $this->event();
        $this->actionArgNum = 1;
        $this->priority     = 30;

        parent::__construct();
    }

    /** The normalised event name, without the `smb2b_crm_` prefix. */
    abstract protected function event(): string;

    abstract protected function label(): string;

    abstract protected function description(): string;

    /**
     * Extra condition fields, FluentCRM field-definition shape.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function conditions(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function conditionDefaults(): array
    {
        return [];
    }

    /**
     * Whether this event matches the funnel's extra conditions.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $conditions
     */
    protected function matches(array $payload, array $conditions): bool
    {
        return true;
    }

    /**
     * The id FluentCRM records as the funnel's source reference.
     *
     * @param array<string, mixed> $payload
     */
    protected function referenceId(array $payload): int
    {
        return (int) ($payload['user_id'] ?? 0);
    }

    public function getTrigger()
    {
        return [
            'category'    => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'label'       => $this->label(),
            'description' => $this->description(),
            'svg'         => self::ICON,
        ];
    }

    public function getFunnelSettingsDefaults()
    {
        return ['subscription_status' => 'subscribed'];
    }

    public function getSettingsFields($funnel)
    {
        return [
            'title'     => $this->label(),
            'sub_title' => $this->description(),
            'fields'    => [
                'subscription_status'      => [
                    'type'        => 'option_selectors',
                    'option_key'  => 'editable_statuses',
                    'is_multiple' => false,
                    'label'       => __('Subscription Status', 'softminal-b2b-wholesale-for-woocommerce'),
                    'placeholder' => __('Select Status', 'softminal-b2b-wholesale-for-woocommerce'),
                ],
                'subscription_status_info' => [
                    'type'       => 'html',
                    'info'       => '<b>' . __('A double opt-in email will be sent to new contacts.', 'softminal-b2b-wholesale-for-woocommerce') . '</b>',
                    'dependency' => [
                        'depends_on' => 'subscription_status',
                        'operator'   => '=',
                        'value'      => 'pending',
                    ],
                ],
            ],
        ];
    }

    public function getFunnelConditionDefaults($funnel)
    {
        return array_merge(
            ['update_type' => 'update', 'run_multiple' => 'no'],
            $this->conditionDefaults()
        );
    }

    public function getConditionFields($funnel)
    {
        $fields = [
            'update_type' => [
                'type'    => 'radio',
                'label'   => __('If the contact already exists?', 'softminal-b2b-wholesale-for-woocommerce'),
                'help'    => __('What happens when the customer is already a contact in FluentCRM.', 'softminal-b2b-wholesale-for-woocommerce'),
                'options' => FunnelHelper::getUpdateOptions(),
            ],
        ];

        $fields += $this->conditions();

        $fields['run_multiple'] = [
            'type'        => 'yes_no_check',
            'label'       => '',
            'check_label' => __('Restart the automation for a contact who is already in it', 'softminal-b2b-wholesale-for-woocommerce'),
            'inline_help' => __('Off: a contact already in this automation is skipped. On: they are removed and start again from the top.', 'softminal-b2b-wholesale-for-woocommerce'),
        ];

        return $fields;
    }

    public function handle($funnel, $originalArgs)
    {
        $payload = is_array($originalArgs[0] ?? null) ? $originalArgs[0] : [];
        $userId  = (int) ($payload['user_id'] ?? 0);

        if ($userId <= 0) {
            return;
        }

        $subscriberData = FunnelHelper::prepareUserData($userId);

        if (empty($subscriberData['email'])) {
            return;
        }

        $willProcess = $this->isProcessable($funnel, $subscriberData, $payload);
        // FluentCRM's own per-trigger gate, applied exactly as its built-in triggers do.
        $willProcess = apply_filters('fluentcrm_funnel_will_process_' . $this->triggerName, $willProcess, $funnel, $subscriberData, $originalArgs); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        if (!$willProcess) {
            return;
        }

        $subscriberData           = wp_parse_args($subscriberData, $funnel->settings);
        $subscriberData['status'] = $subscriberData['subscription_status'] ?? 'subscribed';
        unset($subscriberData['subscription_status']);

        (new FunnelProcessor())->startFunnelSequence($funnel, $subscriberData, [
            'source_trigger_name' => $this->triggerName,
            'source_ref_id'       => $this->referenceId($payload),
        ]);
    }

    /**
     * @param array<string, mixed> $subscriberData
     * @param array<string, mixed> $payload
     */
    private function isProcessable($funnel, array $subscriberData, array $payload): bool
    {
        $conditions = (array) $funnel->conditions;
        $subscriber = FunnelHelper::getSubscriber($subscriberData['email']);

        if (($conditions['update_type'] ?? 'update') === 'skip_all_if_exist' && $subscriber) {
            return false;
        }

        if (!$this->matches($payload, $conditions)) {
            return false;
        }

        if ($subscriber && FunnelHelper::ifAlreadyInFunnel($funnel->id, $subscriber->id)) {
            if (($conditions['run_multiple'] ?? 'no') !== 'yes') {
                return false;
            }

            FunnelHelper::removeSubscribersFromFunnel($funnel->id, [$subscriber->id]);
        }

        return true;
    }

    /**
     * A multi-select whose chosen ids are compared to a payload value.
     * Empty selection = any.
     *
     * @param array<string, mixed> $conditions
     * @param mixed $value
     */
    protected static function selectedOrAny(array $conditions, string $key, $value): bool
    {
        $selected = array_filter(array_map('strval', (array) ($conditions[$key] ?? [])), 'strlen');

        if (!$selected) {
            return true;
        }

        return in_array((string) $value, $selected, true);
    }

    /**
     * @param array<string|int, string> $pairs id => title
     * @return array<int, array{id: string, title: string}>
     */
    protected static function options(array $pairs): array
    {
        $options = [];

        foreach ($pairs as $id => $title) {
            $options[] = ['id' => (string) $id, 'title' => (string) $title];
        }

        return $options;
    }
}
