<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\AbilityLog;

/**
 * One B2B Suite ability: a thin adapter over a Model or Service.
 *
 * A concrete ability declares its name, copy, schemas and execute() — the
 * base class owns registration and the gate, so no ability can forget them.
 * Every channel (MCP, REST, WP-CLI) enters through run().
 */
abstract class Ability
{
    public const NAMESPACE = 'b2b-suite';

    /** The verb-noun slug, e.g. `list-groups`; registered as `b2b-suite/list-groups`. */
    abstract public function name(): string;

    abstract public function label(): string;

    /**
     * What the ability does and when to use it. This is read by the model, so
     * it is ours alone — never interpolate merchant or customer text into it.
     */
    abstract public function description(): string;

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error
     */
    abstract protected function execute(array $input);

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return Schema::noInput();
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(): array
    {
        return ['type' => 'object'];
    }

    /**
     * @return array<string, bool|null>
     */
    public function annotations(): array
    {
        return ['readonly' => true, 'destructive' => false, 'idempotent' => true];
    }

    /**
     * How MCP exposes it: a `tool` the assistant calls, or a `prompt` the
     * merchant picks to start a guided task (see PromptAbility).
     */
    public function mcpType(): string
    {
        return 'tool';
    }

    public function fullName(): string
    {
        return self::NAMESPACE . '/' . $this->name();
    }

    public function register(): void
    {
        // WordPress 6.9+; Registry::init() never hooks this in on older sites.
        if (!function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability($this->fullName(), [
            'label'               => $this->label(),
            'description'         => $this->description(),
            'category'            => self::NAMESPACE,
            'input_schema'        => $this->inputSchema(),
            'output_schema'       => $this->outputSchema(),
            'execute_callback'    => [$this, 'run'],
            'permission_callback' => [Gate::class, 'canUse'],
            'meta'                => [
                'annotations'  => $this->annotations(),
                'public'       => true,
                'show_in_rest' => true,
                'mcp'          => ['public' => true, 'type' => $this->mcpType()],
            ],
        ]);
    }

    public function isReadonly(): bool
    {
        return !empty($this->annotations()['readonly']);
    }

    /**
     * The one door every channel (MCP, REST, WP-CLI) comes through: the
     * switch, last-use tracking, the audit row, and secret stripping happen
     * here, so a concrete ability cannot forget them.
     *
     * @param mixed $input
     * @return array<string, mixed>|\WP_Error
     */
    public function run($input = null)
    {
        if (!Gate::enabled()) {
            return new \WP_Error(
                'abilities_disabled',
                __('AI Connect is switched off in B2B Suite → Settings → AI Connect.', 'softminal-b2b-wholesale-for-woocommerce')
            );
        }

        $input   = is_array($input) ? $input : [];
        $started = microtime(true);

        Usage::touch($this->fullName());

        $result = $this->execute($input);

        if (!is_wp_error($result)) {
            $result = Secrets::redact($result);
        }

        // Reads are audited only while customer data can leave the site
        // (Decision 20); writes log themselves from Phase 2.
        if ($this->isReadonly() && Gate::piiEnabled()) {
            Audit::record(
                $this->fullName(),
                is_wp_error($result) ? AbilityLog::STATUS_ERROR : AbilityLog::STATUS_READ,
                $input,
                is_wp_error($result) ? $result->get_error_message() : $this->summarize($result),
                null,
                is_array($result) && isset($result['items']) ? count((array) $result['items']) : 0,
                (int) round((microtime(true) - $started) * 1000)
            );
        }

        return $result;
    }

    /**
     * A one-line, data-free summary of a result for the audit log.
     *
     * @param array<string, mixed> $result
     */
    protected function summarize(array $result): string
    {
        if (isset($result['items'], $result['total'])) {
            return sprintf('%d of %d', count((array) $result['items']), (int) $result['total']);
        }

        return '';
    }

    /**
     * Whether customer data (emails, names, VAT numbers, business fields) may
     * be returned. Off by default (Decision 6).
     */
    protected function pii(): bool
    {
        return Gate::piiEnabled();
    }

    /**
     * Money the project way: the raw amount for arithmetic, and the store's
     * own formatting with the HTML and entities wc_price() adds stripped.
     *
     * @return array{amount: float, formatted: string, currency: string}
     */
    protected function money(float $amount): array
    {
        return [
            'amount'    => round($amount, wc_get_price_decimals()),
            'formatted' => html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8'),
            'currency'  => get_woocommerce_currency(),
        ];
    }

    /**
     * An error the client can read and act on.
     */
    protected function notFound(string $message): \WP_Error
    {
        return new \WP_Error('not_found', $message);
    }
}
