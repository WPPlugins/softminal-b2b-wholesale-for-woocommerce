<?php

namespace SoftminalB2B\Http\Controllers\Concerns;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Pricing\ProductVendor;
use SoftminalB2B\Pricing\VendorContext;

/**
 * Makes a rule controller (price or quantity) ownership-aware, so the same
 * endpoints serve both the marketplace admin and a self-service vendor.
 *
 * Core stays marketplace-agnostic: it learns "this request belongs to vendor N"
 * only through the `smb2b_vendor_context` seam (which the Dokan bridge answers on
 * a vendor-dashboard request). When a vendor is acting, the controller:
 *   - lists only rules that vendor owns (`owner_id`),
 *   - stamps new rules with the vendor's ownership,
 *   - refuses to edit or delete a rule the vendor does not own,
 *   - and accepts only rules scoped to that vendor's own catalogue — the
 *     `vendor` scope for their own id, or a `product` rule whose product they
 *     author (WholesaleX's post_author ownership rule; variations resolve to the
 *     parent first, which `ProductVendor` already does).
 *
 * The admin (the default context) is unaffected and manages every rule.
 */
trait VendorOwnedRules
{
    /**
     * The owner_type value that marks a vendor-owned rule. A method rather than a
     * trait constant: trait constants require PHP 8.2 and this suite supports 8.1.
     */
    private static function ownerTypeVendor(): string
    {
        return 'vendor';
    }

    /**
     * The acting vendor id, or 0 when the request is the marketplace admin.
     */
    protected function actingVendorId(): int
    {
        $context = VendorContext::current();

        return !empty($context['is_vendor']) ? (int) $context['vendor_id'] : 0;
    }

    /**
     * Whether the caller is the marketplace admin (may manage every rule). A
     * request that is neither a scoped vendor nor an admin (`can_manage` false,
     * no vendor id) is unprivileged and must be denied everywhere below.
     *
     * Defence in depth: an admin route already requires `manage_woocommerce`, and
     * the Dokan bridge only exposes the vendor routes to enabled sellers. Honouring
     * `can_manage` here means a future seam mistake — a non-admin reaching these
     * controllers without a vendor id — can never fall through to admin power.
     */
    protected function isMarketplaceAdmin(): bool
    {
        $context = VendorContext::current();

        return empty($context['is_vendor']) && !empty($context['can_manage']);
    }

    /**
     * Restrict a list query to the acting vendor's own rules. Admins see every
     * rule; an unprivileged caller (neither vendor nor admin) sees none.
     *
     * @param mixed $query
     * @return mixed
     */
    protected function scopeToVendor($query)
    {
        $vendorId = $this->actingVendorId();

        if ($vendorId > 0) {
            return $query
                ->andWhere('owner_type', '=', self::ownerTypeVendor())
                ->andWhere('owner_id', '=', $vendorId);
        }

        if ($this->isMarketplaceAdmin()) {
            return $query;
        }

        // Neither a scoped vendor nor an admin: match nothing (ids are positive).
        return $query->andWhere('id', '=', 0);
    }

    /**
     * Stamp the acting vendor's ownership onto a new rule's attributes. Admin
     * rules are left owner-less (null), as before.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    protected function withVendorOwner(array $attributes): array
    {
        $vendorId = $this->actingVendorId();

        if ($vendorId > 0) {
            $attributes['owner_id']   = $vendorId;
            $attributes['owner_type'] = self::ownerTypeVendor();
        }

        return $attributes;
    }

    /**
     * Whether the acting user may manage (edit/delete) an existing rule. Admins
     * always may; a vendor only their own rules.
     *
     * @param object $rule
     */
    protected function mayManageRule($rule): bool
    {
        $vendorId = $this->actingVendorId();

        if ($vendorId <= 0) {
            // Admin manages every rule; an unprivileged caller manages none.
            return $this->isMarketplaceAdmin();
        }

        return (int) ($rule->owner_id ?? 0) === $vendorId
            && (string) ($rule->owner_type ?? '') === self::ownerTypeVendor();
    }

    /**
     * Validate that a vendor may create/edit a rule with this scope and target.
     * Returns an error message, or null when allowed (and always null for admins).
     */
    protected function vendorScopeError(string $scope, int $objectId): ?string
    {
        $vendorId = $this->actingVendorId();

        if ($vendorId <= 0) {
            // Admin may create any scope; an unprivileged caller may create none.
            return $this->isMarketplaceAdmin()
                ? null
                : __('You are not allowed to manage pricing rules.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // A vendor may price their whole catalogue…
        if ($scope === 'vendor') {
            return $objectId === $vendorId
                ? null
                : __('You can only set pricing for your own store.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // …or a single product they own (author). Variations resolve to parent.
        if ($scope === 'product') {
            return ProductVendor::for($objectId) === $vendorId
                ? null
                : __('You can only set pricing for your own products.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Store-wide, category, tag and per-customer rules span vendors, so a
        // vendor cannot create them.
        return __('You can only set pricing for your own products or store.', 'softminal-b2b-wholesale-for-woocommerce');
    }
}
