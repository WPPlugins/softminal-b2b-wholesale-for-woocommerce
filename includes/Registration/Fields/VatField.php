<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A VAT / tax-ID field. Phase 1 normalizes the number (uppercase, no spaces)
 * and does a loose format check. Live VIES validation — on submit and via a
 * REST live-check — is wired in Phase 4/6 through the marked seam; it is not a
 * Phase 1 dependency, and this free repo ships no VIES client yet.
 *
 * @see docs/FORM_BUILDER_PLAN.md "How ours wins" — VAT field type (VIES)
 */
class VatField extends AbstractField
{
    public function type(): string
    {
        return 'vat';
    }

    public function sanitize($raw, array $field)
    {
        $raw = strtoupper(sanitize_text_field(wp_unslash((string) $raw)));

        // A VAT number is letters and digits only; drop separators/spaces.
        return preg_replace('/[^A-Z0-9]/', '', $raw);
    }

    public function validate($value, array $field): ?string
    {
        $error = parent::validate($value, $field);

        if ($error !== null) {
            return $error;
        }

        if ($value === '') {
            return null;
        }

        // Loose structural check: country prefix is validated properly by VIES.
        if (!preg_match('/^[A-Z0-9]{4,14}$/', (string) $value)) {
            return __('Please enter a valid VAT / tax ID.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Phase 4/6 seam: run the VIES check here (europa.eu) and surface an
        // "unverified" message per the merchant's fallback setting.

        return null;
    }
}
