<?php

namespace SoftminalB2B\Integrations\FluentCRM\Support;

if (!defined('ABSPATH')) {
    exit;
}

use FluentCrm\App\Services\Funnel\BaseAction;
use FluentCrm\App\Services\Funnel\FunnelHelper;
use SoftminalB2B\Integrations\FluentCRM\Contact;
use SoftminalB2B\Integrations\FluentCRM\DataProvider;
use SoftminalB2B\Services\Settings;

/**
 * An automation step that changes a B2B account — the one place in the
 * bridge where the CRM writes back. A funnel step that grants wholesale
 * pricing is a privilege surface (a public form could otherwise
 * price-promote an arbitrary email), so every action passes the same gates,
 * in order, before perform() runs:
 *
 *  1. Write-back is enabled in Settings → Integrations (off by default).
 *     The step stays registered either way, so a funnel never silently
 *     breaks — it is marked skipped and the reason is noted on the contact.
 *  2. The contact is linked to a real WP user. Never create an account,
 *     never act on an email-only contact.
 *  3. That user is not staff (manage_woocommerce).
 *
 * perform() then runs with Contact::$suppress raised, so the domain events
 * it causes do not re-sync or re-trigger mid-flight; the contact is synced
 * once afterwards. Every outcome — done, skipped, refused — is written to
 * the contact's FluentCRM notes and fired as `smb2b_crm_writeback`, the
 * audit seam.
 *
 * Only ever instantiated from the bridge's boot (FluentCRM present).
 */
abstract class BaseB2BAction extends BaseAction
{
    public const CATEGORY = 'B2B Suite';

    public function __construct()
    {
        $this->actionName = 'smb2b_' . $this->key();
        $this->priority   = 30;

        parent::__construct();
    }

    /** Short machine name; the FluentCRM action name is `smb2b_{key}`. */
    abstract protected function key(): string;

    abstract protected function title(): string;

    abstract protected function description(): string;

    /**
     * Default settings for a new step.
     *
     * @return array<string, mixed>
     */
    abstract protected function defaults(): array;

    /**
     * The step's settings fields, FluentCRM field-definition shape.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function fields(): array;

    /**
     * Do the change for this customer. Return a short past-tense summary
     * for the audit note on success, or a WP_Error whose message says why
     * nothing was changed (the step is then marked skipped).
     *
     * @param array<string, mixed> $settings
     * @return string|\WP_Error
     */
    abstract protected function perform(int $userId, array $settings);

    public function getBlock()
    {
        return [
            'category'    => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'title'       => $this->title(),
            'description' => $this->description(),
            'icon'        => 'fc-icon-wp_user_meta',
            'settings'    => $this->defaults(),
        ];
    }

    public function getBlockFields()
    {
        $fields = $this->fields();

        if (Settings::get('crm_allow_writeback') !== 'yes') {
            $fields = [
                'smb2b_writeback_off' => [
                    'type' => 'html',
                    'info' => '<div style="padding:10px 12px;border-left:3px solid #dba617;background:#fcf9e8">'
                        . esc_html__('Write-back is off in B2B Suite → Settings → Integrations, so this step will be skipped until a shop manager allows automations to change B2B accounts.', 'softminal-b2b-wholesale-for-woocommerce')
                        . '</div>',
                ],
            ] + $fields;
        }

        return [
            'title'     => $this->title(),
            'sub_title' => $this->description(),
            'fields'    => $fields,
        ];
    }

    public function handle($subscriber, $sequence, $funnelSubscriberId, $funnelMetric)
    {
        $settings = wp_parse_args((array) ($sequence->settings ?? []), $this->defaults());
        $userId   = (int) ($subscriber->user_id ?? 0);

        $refusal = $this->gate($userId);

        if ($refusal !== null) {
            $this->finish($subscriber, $sequence, $funnelSubscriberId, $userId, 'skipped', $refusal);
            return;
        }

        $wasSuppressed     = Contact::$suppress;
        Contact::$suppress = true;

        try {
            $result = $this->perform($userId, $settings);
        } catch (\Throwable $e) {
            $result = new \WP_Error('smb2b_crm_writeback_failed', $e->getMessage());
        } finally {
            Contact::$suppress = $wasSuppressed;
        }

        if (is_wp_error($result)) {
            $this->finish($subscriber, $sequence, $funnelSubscriberId, $userId, 'skipped', $result->get_error_message());
            return;
        }

        DataProvider::flush($userId);
        Contact::sync($userId, true);

        $this->finish($subscriber, $sequence, $funnelSubscriberId, $userId, 'done', (string) $result);
    }

    /**
     * The gates, in order. Null = allowed; otherwise the reason it is not.
     */
    public function gate(int $userId): ?string
    {
        if (Settings::get('crm_allow_writeback') !== 'yes') {
            return __('Write-back is off in B2B Suite → Settings → Integrations.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($userId <= 0 || !get_userdata($userId)) {
            return __('This contact is not linked to a customer account, and automations never create one.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if (user_can($userId, 'manage_woocommerce')) {
            return __('This contact is a staff account, which automations never change.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }

    /**
     * Record the outcome on the contact and through the audit seam, and mark
     * the step skipped when nothing was changed.
     */
    private function finish($subscriber, $sequence, $funnelSubscriberId, int $userId, string $outcome, string $message): void
    {
        if ($outcome !== 'done') {
            FunnelHelper::changeFunnelSubSequenceStatus($funnelSubscriberId, $sequence->id, 'skipped');
        }

        $funnelId = (int) ($sequence->funnel_id ?? 0);

        \FluentCrm\App\Models\SubscriberNote::create([
            'subscriber_id' => (int) $subscriber->id,
            'type'          => 'system_log',
            'title'         => $outcome === 'done'
                ? sprintf(
                    /* translators: %s: action title */
                    __('B2B Suite: %s', 'softminal-b2b-wholesale-for-woocommerce'),
                    $this->title()
                )
                : sprintf(
                    /* translators: %s: action title */
                    __('B2B Suite: %s (skipped)', 'softminal-b2b-wholesale-for-woocommerce'),
                    $this->title()
                ),
            'description'   => esc_html(sprintf(
                /* translators: 1: what happened, 2: automation id, 3: step id */
                __('%1$s — automation #%2$d, step #%3$d.', 'softminal-b2b-wholesale-for-woocommerce'),
                $message,
                $funnelId,
                (int) ($sequence->id ?? 0)
            )),
            'created_by'    => 0,
        ]);

        /**
         * Fires for every B2B write-back attempt from a FluentCRM automation,
         * whether it changed the account or was refused — the audit seam.
         *
         * @param string $action     The FluentCRM action name, e.g. smb2b_approve_application.
         * @param string $outcome    'done' or 'skipped'.
         * @param int    $userId     The customer (0 when the contact had none).
         * @param string $message    What changed, or why nothing did.
         * @param int    $funnelId
         * @param int    $sequenceId
         */
        do_action('smb2b_crm_writeback', $this->actionName, $outcome, $userId, $message, $funnelId, (int) ($sequence->id ?? 0));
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
