<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\AbilityLog;

/**
 * An ability that changes the store. A concrete write only plans and applies;
 * this class owns the rest, so none of it can be forgotten:
 *
 * 1. the write / destructive switches and the rate cap;
 * 2. plan(): validate and describe the change, touching nothing — any invalid
 *    item means no token and nothing commits (Decision 16);
 * 3. dry_run → the preview plus a confirm_token (Decision 5);
 * 4. a commit without a matching token gets the preview back instead
 *    (confirm_required), unless the merchant turned confirmation off;
 * 5. apply(), then one audit row for the whole call, with before/after.
 */
abstract class WriteAbility extends Ability
{
    public const STATUS_PREVIEW          = 'preview';
    public const STATUS_CONFIRM_REQUIRED = 'confirm_required';
    public const STATUS_INVALID          = 'invalid';
    public const STATUS_DONE             = 'done';

    /** Trash / reject: needs the destructive switch on top of writes. */
    protected bool $destructive = false;

    /** Repeating the same call changes nothing further. */
    protected bool $idempotent = false;

    /**
     * Input properties, without the dry_run / confirm_token envelope.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function fields(): array;

    /**
     * Validate and describe the change without writing anything.
     *
     * @param array<string, mixed> $input
     * @return array{summary: string, items: array<int, array<string, mixed>>, errors?: array<int, array<string, mixed>>, state?: mixed}|\WP_Error
     *         `errors` lists invalid items; `state` is what the confirm token binds to (Decision 32).
     */
    abstract protected function plan(array $input);

    /**
     * Apply a valid plan.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $plan
     * @return array{summary: string, items: array<int, array<string, mixed>>, changes: array<int, mixed>}|\WP_Error
     */
    abstract protected function apply(array $input, array $plan);

    /**
     * @return array<int, string>
     */
    protected function required(): array
    {
        return [];
    }

    public function annotations(): array
    {
        return ['readonly' => false, 'destructive' => $this->destructive, 'idempotent' => $this->idempotent];
    }

    public function isDestructive(): bool
    {
        return $this->destructive;
    }

    public function inputSchema(): array
    {
        return Schema::input($this->fields() + [
            'dry_run'       => ['type' => 'boolean', 'description' => 'Preview the change without making it. Returns a confirm_token.'],
            'confirm_token' => ['type' => 'string', 'description' => 'The token the preview of exactly this input returned. Required to commit.'],
        ], $this->required());
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'status'        => ['type' => 'string', 'enum' => [self::STATUS_PREVIEW, self::STATUS_CONFIRM_REQUIRED, self::STATUS_INVALID, self::STATUS_DONE]],
                'summary'       => ['type' => 'string'],
                'items'         => ['type' => 'array', 'items' => ['type' => 'object']],
                'errors'        => ['type' => 'array', 'items' => ['type' => 'object']],
                'confirm_token' => ['type' => 'string'],
                'expires_at'    => ['type' => 'string'],
                'message'       => ['type' => 'string'],
            ],
        ];
    }

    final protected function execute(array $input)
    {
        $started = microtime(true);
        $token   = (string) ($input['confirm_token'] ?? '');
        $dryRun  = !empty($input['dry_run']);
        unset($input['dry_run'], $input['confirm_token']);

        $refusal = $this->refusal();

        if ($refusal) {
            $this->log(AbilityLog::STATUS_DENIED, $input, $refusal->get_error_message(), $started);
            return $refusal;
        }

        if (!RateLimit::hit()) {
            $error = new \WP_Error('rate_limited', sprintf(
                /* translators: %d: writes allowed per minute */
                __('Too many changes: AI assistants may make %d per minute. Wait a minute and try again.', 'softminal-b2b-wholesale-for-woocommerce'),
                RateLimit::perMinute()
            ));
            $this->log(AbilityLog::STATUS_RATE_LIMITED, $input, $error->get_error_message(), $started);
            return $error;
        }

        $plan = $this->plan($input);

        if (is_wp_error($plan)) {
            $this->log(AbilityLog::STATUS_ERROR, $input, $plan->get_error_message(), $started);
            return $plan;
        }

        if (!empty($plan['errors'])) {
            $this->log(AbilityLog::STATUS_DRY_RUN, $input, __('Rejected: some items are invalid.', 'softminal-b2b-wholesale-for-woocommerce'), $started);

            return [
                'status'  => self::STATUS_INVALID,
                'summary' => $plan['summary'],
                'items'   => $plan['items'],
                'errors'  => $plan['errors'],
                'message' => __('Nothing was changed. Fix the items listed in errors and preview again.', 'softminal-b2b-wholesale-for-woocommerce'),
            ];
        }

        $actor       = get_current_user_id();
        $fingerprint = md5((string) wp_json_encode($plan['state'] ?? null));
        $confirmed   = $token !== '' && ConfirmToken::verify($token, $this->fullName(), $input, $actor, $fingerprint);

        if ($dryRun || (Gate::requireConfirm() && !$confirmed)) {
            $fresh = ConfirmToken::issue($this->fullName(), $input, $actor, $fingerprint);
            $this->log(AbilityLog::STATUS_DRY_RUN, $input, $plan['summary'], $started, count($plan['items']));

            if ($dryRun) {
                $message = __('Nothing has changed yet. Show this preview to the merchant; to apply it, call again with the same input and this confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
            } elseif ($token !== '') {
                $message = __('The confirm_token no longer matches: the input changed, the data changed since the preview, or it expired. Nothing was changed — here is a fresh preview and token.', 'softminal-b2b-wholesale-for-woocommerce');
            } else {
                $message = __('Changes need confirming first. Nothing was changed — show this preview to the merchant, then call again with this confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
            }

            return [
                'status'        => $dryRun ? self::STATUS_PREVIEW : self::STATUS_CONFIRM_REQUIRED,
                'summary'       => $plan['summary'],
                'items'         => $plan['items'],
                'confirm_token' => $fresh,
                'expires_at'    => (string) ConfirmToken::expiresAt($fresh),
                'message'       => $message,
            ];
        }

        $result = $this->apply($input, $plan);

        if (is_wp_error($result)) {
            $this->log(AbilityLog::STATUS_ERROR, $input, $result->get_error_message(), $started);
            return $result;
        }

        $logId = $this->log(AbilityLog::STATUS_OK, $input, $result['summary'], $started, count($result['items']), $result['changes']);

        /**
         * Fires after an AI Connect write is applied — for FluentCRM,
         * webhooks or your own notifications.
         *
         * @param string               $ability e.g. b2b-suite/create-group
         * @param array<string, mixed> $input
         * @param array<string, mixed> $result  summary + items
         * @param int|null             $logId   The audit row.
         */
        do_action('smb2b_ability_executed', $this->fullName(), $input, $result, $logId);

        return [
            'status'  => self::STATUS_DONE,
            'summary' => $result['summary'],
            'items'   => $result['items'],
        ];
    }

    private function refusal(): ?\WP_Error
    {
        if (!Gate::writesEnabled()) {
            return new \WP_Error('writes_disabled', __('Changes by AI assistants are switched off. The store owner can allow them in B2B Suite → Settings → AI Connect.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($this->destructive && !Gate::destructiveEnabled()) {
            return new \WP_Error('destructive_disabled', __('Trashing and rejecting by AI assistants is switched off. The store owner can allow it in B2B Suite → Settings → AI Connect.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return null;
    }

    /**
     * @param array<string, mixed>   $input
     * @param array<int, mixed>|null $changes
     */
    private function log(string $status, array $input, string $summary, float $started, int $items = 0, ?array $changes = null): ?int
    {
        return Audit::record($this->fullName(), $status, $input, $summary, $changes, $items, (int) round((microtime(true) - $started) * 1000));
    }
}
