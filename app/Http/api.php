<?php

namespace SoftminalB2B\Http;

use SoftminalB2B\Http\Controllers\BogoController;
use SoftminalB2B\Http\Controllers\CartDiscountsController;
use SoftminalB2B\Http\Controllers\CustomersController;
use SoftminalB2B\Http\Controllers\FeedbackController;
use SoftminalB2B\Http\Controllers\IntegrationsController;
use SoftminalB2B\Http\Controllers\DocumentsController;
use SoftminalB2B\Import\ImportController;
use SoftminalB2B\Http\Controllers\GroupsController;
use SoftminalB2B\Http\Controllers\LookupController;
use SoftminalB2B\Http\Controllers\MessagesController;
use SoftminalB2B\Http\Controllers\BuyerMessagesController;
use SoftminalB2B\Http\Controllers\AbilitiesController;
use SoftminalB2B\Http\Controllers\PriceRulesController;
use SoftminalB2B\Http\Controllers\PurchaseListsController;
use SoftminalB2B\Http\Controllers\PricingController;
use SoftminalB2B\Http\Controllers\QuantityRulesController;
use SoftminalB2B\Http\Controllers\RegistrationFormsController;
use SoftminalB2B\Http\Controllers\RegistrationsController;
use SoftminalB2B\Http\Controllers\SettingsController;
use SoftminalB2B\Http\Controllers\StatusController;
use SoftminalB2B\Http\Controllers\StorefrontController;
use SoftminalB2B\Framework\Http\Routing\Route;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin API (`smb2b/v1`), per IMPLEMENTATION §2.
 *
 * Every route here manages shop configuration, so all of them require
 * `manage_woocommerce`. Buyer-facing and public routes arrive with Pro and
 * must be ownership-checked individually — none may inherit this group.
 */
Route::middleware('can:manage_woocommerce')->group(function () {

    Route::prefix('groups')->group(function () {
        Route::get('/', [GroupsController::class, 'index']);
        Route::post('/', [GroupsController::class, 'store']);
        Route::get('{id}', [GroupsController::class, 'show']);
        Route::put('{id}', [GroupsController::class, 'update']);
        Route::delete('{id}', [GroupsController::class, 'destroy']);
        Route::post('{id}/restore', [GroupsController::class, 'restore']);
        Route::delete('{id}/permanent', [GroupsController::class, 'forceDestroy']);

        Route::get('{id}/members', [GroupsController::class, 'members']);
        Route::post('{id}/members', [GroupsController::class, 'assign']);
    });

    Route::prefix('rules')->group(function () {
        Route::get('/', [PriceRulesController::class, 'index']);
        // CSV (G7). Literal paths, registered before the {id} routes.
        Route::get('export', [PriceRulesController::class, 'exportCsv']);
        Route::post('import', [PriceRulesController::class, 'importCsv']);
        Route::post('/', [PriceRulesController::class, 'store']);
        Route::put('{id}', [PriceRulesController::class, 'update']);
        Route::delete('{id}', [PriceRulesController::class, 'destroy']);
        Route::post('{id}/restore', [PriceRulesController::class, 'restore']);
        Route::delete('{id}/permanent', [PriceRulesController::class, 'forceDestroy']);
    });

    Route::prefix('quantity-rules')->group(function () {
        Route::get('/', [QuantityRulesController::class, 'index']);
        Route::post('/', [QuantityRulesController::class, 'store']);
        Route::put('{id}', [QuantityRulesController::class, 'update']);
        Route::delete('{id}', [QuantityRulesController::class, 'destroy']);
        Route::post('{id}/restore', [QuantityRulesController::class, 'restore']);
        Route::delete('{id}/permanent', [QuantityRulesController::class, 'forceDestroy']);
    });

    // Cart discounts (G3): tiered by subtotal, item count or weight.
    Route::prefix('cart-discounts')->group(function () {
        Route::get('/', [CartDiscountsController::class, 'index']);
        Route::post('/', [CartDiscountsController::class, 'store']);
        Route::put('{id}', [CartDiscountsController::class, 'update']);
        Route::delete('{id}', [CartDiscountsController::class, 'destroy']);
        Route::post('{id}/restore', [CartDiscountsController::class, 'restore']);
        Route::delete('{id}/permanent', [CartDiscountsController::class, 'forceDestroy']);
    });

    Route::prefix('bogo')->group(function () {
        Route::get('/', [BogoController::class, 'index']);
        Route::post('/', [BogoController::class, 'store']);
        Route::put('{id}', [BogoController::class, 'update']);
        Route::delete('{id}', [BogoController::class, 'destroy']);
        Route::post('{id}/restore', [BogoController::class, 'restore']);
        Route::delete('{id}/permanent', [BogoController::class, 'forceDestroy']);
    });

    Route::prefix('registrations')->group(function () {
        Route::get('/', [RegistrationsController::class, 'index']);
        Route::post('approve', [RegistrationsController::class, 'approve']);
        Route::post('reject', [RegistrationsController::class, 'reject']);
        Route::post('{id}/approve', [RegistrationsController::class, 'approve']);
        Route::post('{id}/reject', [RegistrationsController::class, 'reject']);
    });

    // Registration form builder (FEATURES C1) — the whole builder is Free.
    // The file route streams an applicant's uploaded file to an admin; it is
    // capability-gated here (manage_woocommerce) and resolves the file from the
    // applicant's stored meta, never an arbitrary path.
    Route::prefix('registration-forms')->group(function () {
        Route::get('/', [RegistrationFormsController::class, 'index']);
        Route::post('/', [RegistrationFormsController::class, 'store']);
        Route::post('preview', [RegistrationFormsController::class, 'preview']);
        Route::get('file/{userId}/{key}', [RegistrationFormsController::class, 'downloadFile']);
        Route::get('{id}', [RegistrationFormsController::class, 'show']);
        Route::put('{id}', [RegistrationFormsController::class, 'update']);
        Route::delete('{id}', [RegistrationFormsController::class, 'destroy']);
        Route::post('{id}/duplicate', [RegistrationFormsController::class, 'duplicate']);
    });

    Route::prefix('customers')->group(function () {
        Route::get('/', [CustomersController::class, 'index']);
        Route::put('{id}/group', [CustomersController::class, 'updateGroup']);
    });

    Route::prefix('documents')->group(function () {
        Route::get('/', [DocumentsController::class, 'index']);
        Route::post('select', [DocumentsController::class, 'select']);
        Route::get('{slug}/preview', [DocumentsController::class, 'preview']);
    });

    // Migration from other B2B plugins — free ("switch in 15 minutes").
    Route::prefix('import')->group(function () {
        Route::get('/', [ImportController::class, 'sources']);
        Route::get('{slug}/preview', [ImportController::class, 'preview']);
        Route::post('{slug}/run', [ImportController::class, 'run']);
    });

    Route::prefix('settings')->group(function () {
        Route::get('/', [SettingsController::class, 'index']);
        Route::post('/', [SettingsController::class, 'update']);
    });

    // Detection state for Settings → Integrations (the toggles save via /settings).
    Route::get('integrations', [IntegrationsController::class, 'index']);

    // Settings → AI Connect status (the on/off switch saves via /settings).
    Route::get('abilities/status', [AbilitiesController::class, 'status']);
    Route::get('abilities/log', [AbilitiesController::class, 'log']);

    // The Price Explainer (A7) and the §2 `/price` query share one handler, so
    // the explanation can never diverge from the resolver.
    Route::get('price', [PricingController::class, 'explain']);

    Route::prefix('status')->group(function () {
        Route::get('/', [StatusController::class, 'index']);
        Route::get('revenue', [StatusController::class, 'revenue']);
        Route::get('sales', [StatusController::class, 'sales']);
        Route::post('complete-setup', [StatusController::class, 'completeSetup']);
        Route::post('create-registration-page', [StatusController::class, 'createRegistrationPage']);
        Route::post('dismiss-review', [StatusController::class, 'dismissReview']);
    });

    Route::prefix('lookup')->group(function () {
        Route::get('products', [LookupController::class, 'products']);
        Route::get('customers', [LookupController::class, 'customers']);
        Route::get('terms', [LookupController::class, 'terms']);
    });

    // Communication & Negotiations — merchant side. Basic messaging is Free;
    // company threads / convert-to-quote arrive with Pro on the same tables.
    Route::prefix('messages')->group(function () {
        Route::get('/', [MessagesController::class, 'index']);
        Route::get('unread-count', [MessagesController::class, 'unreadCount']);
        Route::get('{id}', [MessagesController::class, 'show']);
        Route::post('{id}/reply', [MessagesController::class, 'reply']);
        Route::post('{id}/status', [MessagesController::class, 'setStatus']);
        Route::delete('{id}', [MessagesController::class, 'destroy']);
    });
});

/**
 * AI Connect's Connect card (Decision 17): installing a plugin, creating the
 * agent user and minting its credentials are administrator work. Connect
 * also checks install_plugins / create_users per step (Decision 34).
 */
Route::middleware('can:manage_options')->group(function () {
    Route::prefix('abilities')->group(function () {
        Route::post('connect/install-adapter', [AbilitiesController::class, 'installAdapter']);
        Route::post('agent', [AbilitiesController::class, 'createAgent']);
        Route::put('agent', [AbilitiesController::class, 'updateAgent']);
        Route::delete('agent', [AbilitiesController::class, 'removeAgent']);
        Route::post('connections', [AbilitiesController::class, 'addConnection']);
        Route::delete('connections', [AbilitiesController::class, 'disconnectAll']);
        Route::delete('connections/{uuid}', [AbilitiesController::class, 'revokeConnection']);
    });
});

/**
 * Deactivation-survey feedback. Only someone who can deactivate the plugin can
 * submit it, and it forwards nothing unless they explicitly click Submit.
 */
Route::middleware('can:activate_plugins')->group(function () {
    Route::prefix('feedback')->group(function () {
        Route::post('/deactivation', [FeedbackController::class, 'deactivation']);
    });
});

/**
 * Storefront routes for the bulk order form. `can:read` means any logged-in
 * customer, not a shop manager — these serve buyers, and prices come from the
 * resolver, which already shows guests and pending applicants retail rates.
 */
Route::middleware('can:read')->group(function () {
    Route::prefix('storefront')->group(function () {
        Route::get('products', [StorefrontController::class, 'products']);
        Route::post('bulk-add', [StorefrontController::class, 'bulkAdd']);
        Route::post('quick-add', [StorefrontController::class, 'quickAdd']);

        // Saved purchase lists + one-click reorder. Every method re-checks that
        // the list belongs to the current user (ownership is not leaked).
        Route::get('purchase-lists', [PurchaseListsController::class, 'index']);
        Route::post('purchase-lists', [PurchaseListsController::class, 'store']);
        Route::put('purchase-lists/{id}', [PurchaseListsController::class, 'update']);
        Route::delete('purchase-lists/{id}', [PurchaseListsController::class, 'destroy']);
        Route::post('purchase-lists/{id}/reorder', [PurchaseListsController::class, 'reorder']);
        Route::post('purchase-lists/{id}/share', [PurchaseListsController::class, 'share']);
    });

    // Communication & Negotiations — buyer side. Every method re-checks that the
    // thread belongs to the current user (or their company on Pro).
    Route::prefix('my-messages')->group(function () {
        Route::get('/', [BuyerMessagesController::class, 'index']);
        Route::post('/', [BuyerMessagesController::class, 'store']);
        Route::get('unread-count', [BuyerMessagesController::class, 'unreadCount']);
        Route::get('{id}', [BuyerMessagesController::class, 'show']);
        Route::post('{id}/reply', [BuyerMessagesController::class, 'reply']);
    });
});
