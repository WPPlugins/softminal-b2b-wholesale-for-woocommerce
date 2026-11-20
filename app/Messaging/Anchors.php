<?php

namespace SoftminalB2B\Messaging;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;
use SoftminalB2B\Models\Conversation;

/**
 * Who may attach a conversation to an order, product or quote.
 *
 * An anchor is more than a label: Pro shows a quote's status and agreed total
 * on the thread and routes replies into that quote's negotiation. So an anchor
 * supplied by a buyer is only honoured when the thing it points at is theirs
 * (or their company's), and an anchor already stored on a conversation is only
 * trusted when it matches that conversation's buyer.
 */
class Anchors
{
    /**
     * Whether a buyer may anchor a new conversation to this object.
     */
    public static function allowedFor(string $type, int $id, int $userId, ?int $companyId): bool
    {
        if ($id <= 0 || $userId <= 0) {
            return false;
        }

        switch ($type) {
            case 'order':
                return self::ownsOrder($id, $userId, $companyId);
            case 'product':
                return self::isPublicProduct($id);
            case 'quote':
                return self::ownsQuote($id, $userId, $companyId);
        }

        return false;
    }

    /**
     * Whether a stored quote anchor really belongs to the conversation's buyer
     * (or their company). Only quote anchors carry private data and a reply
     * seam, so every other anchor is trusted as stored.
     */
    public static function trusted(Conversation $conversation): bool
    {
        if (trim((string) $conversation->anchor_type) !== 'quote') {
            return true;
        }

        return self::ownsQuote(
            (int) $conversation->anchor_id,
            (int) $conversation->buyer_id,
            $conversation->company_id ? (int) $conversation->company_id : null
        );
    }

    private static function ownsOrder(int $orderId, int $userId, ?int $companyId): bool
    {
        if (!function_exists('wc_get_order')) {
            return false;
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof \WC_Order) {
            return false;
        }

        if ((int) $order->get_customer_id() === $userId) {
            return true;
        }

        // An order placed for the buyer's company by a colleague.
        return $companyId !== null && (int) $order->get_meta('_smb2b_company_id') === $companyId;
    }

    private static function isPublicProduct(int $productId): bool
    {
        if (!function_exists('wc_get_product')) {
            return false;
        }

        $product = wc_get_product($productId);

        if (!$product) {
            return false;
        }

        // A variation is public when its parent is.
        $parentId = (int) $product->get_parent_id();
        $parent   = $parentId > 0 ? wc_get_product($parentId) : $product;

        return $parent && $parent->get_status() === 'publish' && $product->get_status() === 'publish';
    }

    /**
     * The quotes table is owned by core (Install) even though the feature is
     * Pro, so ownership can be checked here without a Pro model.
     */
    private static function ownsQuote(int $quoteId, int $userId, ?int $companyId): bool
    {
        if ($quoteId <= 0 || $userId <= 0) {
            return false;
        }

        global $wpdb;

        $table = Install::tableName('quotes');

        // $table is a plugin-owned identifier from Install::tableName(), not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $quote = $wpdb->get_row($wpdb->prepare("SELECT user_id, company_id FROM `{$table}` WHERE id = %d", $quoteId));

        if (!$quote) {
            return false;
        }

        if ((int) $quote->user_id === $userId) {
            return true;
        }

        return $companyId !== null && $quote->company_id !== null && (int) $quote->company_id === $companyId;
    }
}
