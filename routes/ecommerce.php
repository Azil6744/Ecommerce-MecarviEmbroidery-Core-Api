<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| E-Commerce API Routes
|--------------------------------------------------------------------------
|
| These routes handle all e-commerce functionality: carts, checkout,
| orders, wallet, profile, disputes, tickets, etc.
|
*/

Route::prefix('ecommerce')->group(function () {
    // Public affiliate endpoints (dynamic program settings + referral click tracking)
    Route::get('affiliate-program-settings', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'publicSettings']);
    // Public Mecarvi Cash (wallet) settings: storefront / user panel hide wallet options when off
    Route::get('/wallet/settings', [\App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class, 'publicSettings']);
    Route::post('affiliate-track/{code}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'trackClick'])->middleware('throttle:60,1');


    // Public E-Commerce Routes (No Auth Required)
    Route::get('/categories', [\App\Http\Controllers\Api\Ecommerce\CategoryController::class, 'index']);
    Route::get('/shipping-methods', [\App\Http\Controllers\Api\Ecommerce\ShippingMethodController::class, 'index']);
    Route::get('/delivery-times', [\App\Http\Controllers\Api\Ecommerce\DeliveryTimeController::class, 'index']);
    Route::get('/delivery-settings', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getDeliverySettings']);
    Route::get('/subscription-plans', [\App\Http\Controllers\Api\Admin\AdminSubscriptionPlanController::class, 'publicIndex'])
        ->middleware('central.auth:optional');
    Route::get('/membership-benefits', [\App\Http\Controllers\Api\Admin\AdminMembershipBenefitController::class, 'publicIndex']);
    // Customer's own membership (user panels). Admin list stays on /admin/memberships.
    Route::get('/memberships', [\App\Http\Controllers\Api\Ecommerce\CustomerMembershipController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::get('/pickup-locations', [\App\Http\Controllers\Api\Ecommerce\PublicPickupLocationController::class, 'index']);
    Route::post('/pickup-locations/eligible', [\App\Http\Controllers\Api\Ecommerce\PublicPickupLocationController::class, 'getEligibleLocations']);
    Route::get('/products', [\App\Http\Controllers\Api\Ecommerce\ProductController::class, 'index']);
    Route::get('/coupons/validate', [\App\Http\Controllers\Api\Admin\EcommerceCouponController::class, 'validateCoupon']);
    // Deals (user panel / business panel / storefront). Business accounts are detected from the token.
    Route::get('/deals', [\App\Http\Controllers\Api\Admin\DealController::class, 'publicIndex'])
        ->middleware('central.auth:optional');
    Route::get('/deals/{idOrSlug}', [\App\Http\Controllers\Api\Admin\DealController::class, 'publicShow'])
        ->middleware('central.auth:optional');
    Route::post('/deals/{idOrSlug}/view', [\App\Http\Controllers\Api\Admin\DealController::class, 'recordView'])
        ->middleware('throttle:30,1');
    Route::get('/checkout/card-config', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'cardConfig']);
    Route::post('/checkout/deal-preview', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'dealPreview'])
        ->middleware('central.auth:optional');
    // Customer logo for the deal bundle builder (signed-in customers).
    Route::post('/deals/{idOrSlug}/upload-logo', [\App\Http\Controllers\Api\Admin\DealController::class, 'uploadBundleLogo'])
        ->middleware(['central.auth', 'throttle:20,1']);
    Route::get('/coupons', [\App\Http\Controllers\Api\Admin\EcommerceCouponController::class, 'publicIndex'])
        ->middleware('central.auth:optional');
    Route::get('/charity-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getCharity']);
    Route::get('/charities', [\App\Http\Controllers\Api\Admin\CharityController::class, 'publicIndex']);
    Route::get('/tips-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTips']);
    Route::get('/packaging-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getPackaging']);
    // Saving prices is staff only: POST /admin/packaging-config.
    Route::get('/turnaround-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTurnaround']);
    // Saving prices is staff only: POST /admin/turnaround-config.
    Route::get('/turnaround-times', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTurnaround']);
    // Saving prices is staff only: POST /admin/turnaround-times.
    Route::get('/loyalty-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getLoyalty']);
    Route::get('/tax-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getPublicTaxConfig']);
    Route::post('/calculate-tax', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'calculateTaxPreview'])
        ->middleware('central.auth:optional');
    Route::get('/payment-gateways', [\App\Http\Controllers\Api\Admin\PaymentGatewayController::class, 'publicIndex']);
    Route::post('/products/{product}/price-preview', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'pricePreview']);
    Route::post('/products/{product}/customization-drafts', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'storeDraft'])
        ->middleware('central.auth:optional');
    Route::get('/products/{product}/coupons', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'coupons']);
    Route::get('/products/{product}/related', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'related']);
    Route::get('/products/{product}', [\App\Http\Controllers\Api\Ecommerce\ProductController::class, 'show']);
    Route::put('/customization-drafts/{draft}', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'updateDraft'])
        ->middleware('central.auth:optional');
    Route::post('/customization-drafts/{draft}/files', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'uploadFile'])
        ->middleware('central.auth:optional');
    Route::post('/customization-drafts/{draft}/submit-order', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'submitOrder'])
        ->middleware('central.auth:optional');
    Route::post('/customization-drafts/{draft}/submit-quote', [\App\Http\Controllers\Api\Ecommerce\ProductCustomizationController::class, 'submitQuote'])
        ->middleware('central.auth:optional');
    Route::post('/order-submissions', [\App\Http\Controllers\Api\Ecommerce\PublicOrderSubmissionController::class, 'store'])
        ->middleware('central.auth:optional');
    Route::post('/quotations', [\App\Http\Controllers\Api\Ecommerce\EcommerceQuotationController::class, 'store'])
        ->middleware(['central.auth:optional', 'throttle:15,1']);
    Route::post('/support-tickets', [\App\Http\Controllers\Api\Ecommerce\EcommerceTicketController::class, 'publicStore'])
        ->middleware(['central.auth:optional', 'throttle:10,1']);
    Route::get('/reviews', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'index'])
        ->middleware('central.auth:optional');
    // Writing a review needs a signed-in customer (reviews are linked to the account).
    Route::post('/reviews', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'store'])
        ->middleware('central.auth');
    Route::get('/product-reviews', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::post('/product-reviews', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'publicStore'])
        ->middleware('central.auth');
    // Write a Review popup: every product of one delivered order, sent together.
    Route::get('/order-reviews/{orderNumber}', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'orderStatus'])
        ->middleware('central.auth');
    Route::post('/order-reviews/{orderNumber}', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'storeForOrder'])
        ->middleware('central.auth');
    Route::get('/products/{product}/can-review', [\App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class, 'canReview'])
        ->middleware('central.auth:optional');
    // Customer panel Q&A page and its Ask a Question popup.
    Route::get('/product-questions/my-summary', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'mySummary'])
        ->middleware('central.auth');
    Route::get('/product-questions/ask-catalog', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'askCatalog'])
        ->middleware('central.auth:optional');
    Route::post('/product-questions/batch', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'storeBatch'])
        ->middleware('central.auth');
    Route::get('/product-questions', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::get('/product-questions/{question}', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'show'])
        ->middleware('central.auth:optional');
    // Asking, answering and reporting need a signed-in customer.
    Route::post('/product-questions', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'store'])
        ->middleware('central.auth');
    Route::post('/product-questions/{question}/replies', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'addReply'])
        ->middleware('central.auth');
    Route::post('/product-questions/{question}/report', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'report'])
        ->middleware('central.auth')->whereNumber('question');
    Route::get('/wishlist/shared/{token}', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'shared']);
    // Only the owner or the guest who placed the order (see OrderAccess).
    Route::get('/payment/orders/{order}', [\App\Http\Controllers\Api\Ecommerce\PaymentController::class, 'showOrder'])
        ->middleware('central.auth:optional');
    // Central's billing job → charge a member's saved card (shared-secret header, no user session).
    Route::post('/internal/memberships/charge-card', [\App\Http\Controllers\Api\Ecommerce\MembershipCardController::class, 'chargeForRenewal']);
    Route::post('/webhooks/stripe', [\App\Http\Controllers\Api\Ecommerce\StripeWebhookController::class, 'handle']);
    Route::post('/payment/process', [\App\Http\Controllers\Api\Ecommerce\PaymentController::class, 'process'])
        ->middleware(['central.auth:optional', 'pin.verified:checkout_payment']);
    Route::post('/payment/stripe/success', [\App\Http\Controllers\Api\Ecommerce\PaymentController::class, 'stripeSuccess'])->middleware('throttle:30,1');
    // Guests come back from PayPal too; the payment is only accepted for the order it was started for.
    Route::match(['get', 'post'], '/payment/paypal/success', [\App\Http\Controllers\Api\Ecommerce\PaymentController::class, 'paypalSuccess'])
        ->middleware(['central.auth:optional', 'throttle:30,1']);
    Route::post('/shipping/calculate-rates', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'calculateRates'])
        ->middleware('central.auth:optional');
    Route::get('/disputes', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::post('/disputes', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class, 'store'])
        ->middleware('central.auth:optional');
    Route::get('/disputes/{id}/messages', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeMessageController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::post('/disputes/{id}/messages', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeMessageController::class, 'store'])
        ->middleware('central.auth:optional');
    Route::get('/dispute-types', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::get('/attributes', [\App\Http\Controllers\Api\Ecommerce\PublicAttributeController::class, 'index']);

    // Gift Cards & Orders (Public / Optional Auth)
    Route::get('/gift-card-orders', [\App\Http\Controllers\Api\Ecommerce\GiftCardOrderController::class, 'customerOrders'])
        ->middleware('central.auth:optional');
    Route::post('/gift-card-orders', [\App\Http\Controllers\Api\Ecommerce\GiftCardOrderController::class, 'store'])
        ->middleware('central.auth:optional');
    Route::get('/gift-card-orders/{id}', [\App\Http\Controllers\Api\Ecommerce\GiftCardOrderController::class, 'show'])
        ->middleware('central.auth:optional');
    Route::post('/payment/gift-card-order', [\App\Http\Controllers\Api\Ecommerce\GiftCardOrderController::class, 'pay'])
        ->middleware('central.auth:optional');
    // Gift card purchase options from Admin → Gift Cards Settings (public: the storefront and panels read it)
    Route::get('/gift-card-settings', [\App\Http\Controllers\Api\Ecommerce\EcommerceGiftCardController::class, 'publicSettings']);
    Route::post('/gift-cards/validate', [\App\Http\Controllers\Api\Ecommerce\EcommerceGiftCardController::class, 'validateCode'])
        ->middleware(['central.auth:optional', 'throttle:30,1']);

    // Vouchers (signed-in customer / business user's own vouchers)
    Route::get('/vouchers', [\App\Http\Controllers\Api\Ecommerce\EcommerceVoucherController::class, 'myVouchers'])
        ->middleware('central.auth:optional');
    Route::get('/vouchers/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceVoucherController::class, 'myVoucherShow'])
        ->whereNumber('id')
        ->middleware('central.auth:optional');
    Route::post('/vouchers/validate', [\App\Http\Controllers\Api\Ecommerce\EcommerceVoucherController::class, 'validateCodes']);
    Route::post('/checkout', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'process'])
        ->middleware('central.auth:optional');
    Route::get('/wallet', [\App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class, 'summary'])
        ->middleware('central.auth:optional');
    Route::post('/wallet/add-funds', [\App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class, 'addFunds'])
        ->middleware('central.auth:optional');
    Route::post('/wallet/deposit', [\App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class, 'addFunds'])
        ->middleware('central.auth:optional');

    // Order Verifications (Customer Routes)
    Route::get('/order-status-files/{order}/{file}', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'file'])
        ->middleware('signed:relative')->whereNumber('order')->name('order-status.file');
    Route::get('/order-verification-documents/{verification}/{document}', [\App\Http\Controllers\Api\Customer\OrderVerificationController::class, 'document'])
        ->middleware('signed:relative')->whereNumber('verification')->name('order-verification.document');
    Route::get('/order-verifications', [\App\Http\Controllers\Api\Customer\OrderVerificationController::class, 'index'])
        ->middleware('central.auth:optional');
    Route::get('/order-verifications/{id}', [\App\Http\Controllers\Api\Customer\OrderVerificationController::class, 'show'])
        ->middleware('central.auth:optional');
    Route::post('/order-verifications/{id}/documents', [\App\Http\Controllers\Api\Customer\OrderVerificationController::class, 'uploadDocuments'])
        ->middleware('central.auth:optional');
    Route::post('/order-verifications/{id}/notes', [\App\Http\Controllers\Api\Customer\OrderVerificationController::class, 'addNote'])
        ->middleware('central.auth:optional');

    // Guest Cart (Session/Cookie based cart could be handled here if needed,
    // but usually we force auth for b2b or manage via local storage on frontend)

    // Cart (Guest & Authenticated)
    Route::middleware(['central.auth:optional'])->group(function () {
        Route::get('/cart', [\App\Http\Controllers\Api\Ecommerce\CartController::class, 'index']);
        Route::post('/cart/items', [\App\Http\Controllers\Api\Ecommerce\CartController::class, 'addItem']);
        Route::put('/cart/items/{id}', [\App\Http\Controllers\Api\Ecommerce\CartController::class, 'updateItem']);
        Route::delete('/cart/items/{id}', [\App\Http\Controllers\Api\Ecommerce\CartController::class, 'removeItem']);
        Route::delete('/cart', [\App\Http\Controllers\Api\Ecommerce\CartController::class, 'clear']);
        Route::post('/loyalty/redeem-preview', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'redeemPreview']);
    });

    // Protected E-Commerce Routes (Auth Required)
    Route::middleware(['central.auth'])->group(function () {

        // Customer Loyalty Summary & Ledger
        Route::get('/loyalty/summary', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'myLoyaltySummary']);
        Route::post('/loyalty/transfer-to-wallet', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'transferToWallet']);
        Route::post('/loyalty/daily-checkin', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'claimDailyCheckin']);
        Route::get('/loyalty/leaderboard', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getLeaderboard']);
        Route::post('/loyalty/redeem-reward', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'redeemReward']);

        // Coupons (Public route defined above with central.auth:optional)

        // Wishlist
        Route::get('/wishlist', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'index']);
        Route::post('/wishlist/items', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'addItem']);
        Route::put('/wishlist/items/{item}', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'updateItem']);
        Route::delete('/wishlist/items/{item}', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'removeItem']);
        Route::delete('/wishlist/items', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'bulkRemoveItems']);
        Route::post('/wishlist/collections', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'createCollection']);
        Route::put('/wishlist/collections/{collection}', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'updateCollection']);
        Route::delete('/wishlist/collections/{collection}', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'deleteCollection']);
        Route::post('/wishlist/add-to-cart', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'addSelectedToCart']);
        Route::post('/wishlist/share', [\App\Http\Controllers\Api\Ecommerce\WishlistController::class, 'share']);

        // Compare Products
        Route::get('/compare-products', [\App\Http\Controllers\Api\Ecommerce\CompareProductController::class, 'index']);
        Route::post('/compare-products', [\App\Http\Controllers\Api\Ecommerce\CompareProductController::class, 'store']);
        Route::delete('/compare-products', [\App\Http\Controllers\Api\Ecommerce\CompareProductController::class, 'clear']);
        Route::delete('/compare-products/{productId}', [\App\Http\Controllers\Api\Ecommerce\CompareProductController::class, 'destroy']);

        // Checkout, Payments & Orders
        Route::match(['get', 'post'], '/payment/paypal/cancel', [\App\Http\Controllers\Api\Ecommerce\PaymentController::class, 'paypalCancel']);
        
        Route::get('/orders/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'stats']);
        Route::post('/orders/{order}/cancel', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'cancel']);
        Route::post('/orders/{order}/tip', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'tip'])
            ->middleware('pin.verified:checkout_payment');
        Route::get('/orders/{order}/invoice', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'invoice']);
        Route::post('/orders/{order}/reorder', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'reorder']);
        Route::patch('/orders/{order}/notes', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'updateNotes']);
        Route::patch('/orders/{order}/address', [\App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class, 'updateAddress']);
        Route::apiResource('orders', \App\Http\Controllers\Api\Ecommerce\EcommerceOrderController::class);

        // Account Profile & Addresses
        Route::get('/profile', [\App\Http\Controllers\Api\Ecommerce\ProfileController::class, 'show']);
        Route::put('/profile', [\App\Http\Controllers\Api\Ecommerce\ProfileController::class, 'update'])
            ->middleware('pin.verified:account_security_change');
        Route::put('/profile/password', [\App\Http\Controllers\Api\Ecommerce\ProfileController::class, 'updatePassword'])
            ->middleware('pin.verified:account_security_change');
        Route::put('/profile/pin', [\App\Http\Controllers\Api\Ecommerce\ProfileController::class, 'updatePin'])
            ->middleware('pin.verified:account_security_change');
        
        Route::put('/addresses/{address}/default', [\App\Http\Controllers\Api\Ecommerce\AddressController::class, 'setDefault']);
        Route::apiResource('addresses', \App\Http\Controllers\Api\Ecommerce\AddressController::class);

        Route::get('/payment-methods', [\App\Http\Controllers\Api\Ecommerce\PaymentMethodController::class, 'index']);
        // Stripe card field setup for the Payment Methods page (same as the membership signup form).
        Route::get('/payment-methods/setup', [\App\Http\Controllers\Api\Ecommerce\MembershipCardController::class, 'setup'])
            ->middleware('real.signin');
        Route::post('/payment-methods', [\App\Http\Controllers\Api\Ecommerce\PaymentMethodController::class, 'store'])
            ->middleware('pin.verified:financial_withdrawal');
        Route::put('/payment-methods/{paymentMethod}/default', [\App\Http\Controllers\Api\Ecommerce\PaymentMethodController::class, 'setDefault'])
            ->middleware('pin.verified:financial_withdrawal');
        Route::delete('/payment-methods/{paymentMethod}', [\App\Http\Controllers\Api\Ecommerce\PaymentMethodController::class, 'destroy'])
            ->middleware('pin.verified:financial_withdrawal');

        Route::get('/bank-accounts', [\App\Http\Controllers\Api\Ecommerce\BankAccountController::class, 'index']);
        Route::post('/bank-accounts', [\App\Http\Controllers\Api\Ecommerce\BankAccountController::class, 'store'])
            ->middleware('pin.verified:financial_withdrawal');
        Route::delete('/bank-accounts/{bankAccount}', [\App\Http\Controllers\Api\Ecommerce\BankAccountController::class, 'destroy'])
            ->middleware('pin.verified:financial_withdrawal');

        // Wallet & Transactions
        Route::get('/wallet', [\App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class, 'summary']);
        Route::apiResource('wallet-transactions', \App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class)
            ->except(['index', 'show'])
            ->middleware('pin.verified:financial_withdrawal');
        Route::apiResource('wallet-transactions', \App\Http\Controllers\Api\Ecommerce\EcommerceWalletTransactionController::class)
            ->only(['index', 'show']);

        // Other E-Commerce Features
        Route::apiResource('quotations', \App\Http\Controllers\Api\Ecommerce\EcommerceQuotationController::class)
            ->except(['store']);
        // Customer self-service (upgrade, downgrade, pause, resume, cancel, reactivate, auto_renew)
        Route::post('memberships/{id}/{action}', [\App\Http\Controllers\Api\Ecommerce\CustomerMembershipController::class, 'action'])
            ->middleware('real.signin');
        Route::get('membership-transactions', [\App\Http\Controllers\Api\Ecommerce\CustomerMembershipController::class, 'transactions']);
        Route::get('membership-transactions/{id}/receipt', [\App\Http\Controllers\Api\Ecommerce\CustomerMembershipController::class, 'receipt']);
        Route::post('membership-transactions/{id}/receipt/email', [\App\Http\Controllers\Api\Ecommerce\CustomerMembershipController::class, 'emailReceipt'])
            ->middleware('throttle:5,1');
        Route::get('membership-savings', [\App\Http\Controllers\Api\Ecommerce\CustomerMembershipController::class, 'savings']);
        Route::get('membership-card-setup', [\App\Http\Controllers\Api\Ecommerce\MembershipCardController::class, 'setup'])
            ->middleware('real.signin');
        Route::apiResource('memberships', \App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class)
            ->except(['index'])
            ->middleware('real.signin');
        Route::apiResource('disputes', \App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class)
            ->except(['index', 'store']);
        Route::apiResource('tickets', \App\Http\Controllers\Api\Ecommerce\EcommerceTicketController::class)
            ->except(['destroy']);

        // Team seats on business memberships
        Route::get('membership-team', [\App\Http\Controllers\Api\Ecommerce\MembershipTeamController::class, 'show']);
        Route::post('membership-team/invite', [\App\Http\Controllers\Api\Ecommerce\MembershipTeamController::class, 'invite']);
        Route::delete('membership-team/{seat}', [\App\Http\Controllers\Api\Ecommerce\MembershipTeamController::class, 'remove'])->whereNumber('seat');
        Route::post('membership-team/invites/{seat}/{decision}', [\App\Http\Controllers\Api\Ecommerce\MembershipTeamController::class, 'respond'])->whereNumber('seat');

        // In-app notifications (panel bell)
        Route::get('notifications', [\App\Http\Controllers\Api\Ecommerce\UserNotificationController::class, 'index']);
        Route::get('notifications/unread-count', [\App\Http\Controllers\Api\Ecommerce\UserNotificationController::class, 'unreadCount']);
        Route::post('notifications/read-all', [\App\Http\Controllers\Api\Ecommerce\UserNotificationController::class, 'markAllRead']);
        Route::post('notifications/{id}/read', [\App\Http\Controllers\Api\Ecommerce\UserNotificationController::class, 'markRead'])->whereNumber('id');
        Route::post('tickets/{ticket}/reply', [\App\Http\Controllers\Api\Ecommerce\EcommerceTicketController::class, 'addReply']);
        Route::post('tickets/{ticket}/attachments', [\App\Http\Controllers\Api\Ecommerce\EcommerceTicketController::class, 'uploadAttachment']);
        Route::get('conversations', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'index']);
        Route::get('conversations/sync', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'sync']);
        Route::get('conversations/options', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'options']);
        Route::post('conversations', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'store']);
        Route::get('conversations/{conversation}', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'show']);
        Route::post('conversations/{conversation}/messages', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'addMessage']);
        Route::post('conversations/{conversation}/close', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'close']);
        Route::put('conversations/{conversation}/priority', [\App\Http\Controllers\Api\Ecommerce\EcommerceConversationController::class, 'updatePriority']);
        Route::get('returns/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::class, 'stats']);
        Route::post('returns/{id}/cancel', [\App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::class, 'cancel']);
        Route::post('returns/{id}/respond-details', [\App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::class, 'respondMoreDetails']);
        Route::post('returns/{id}/tracking', [\App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::class, 'uploadTracking']);
        Route::apiResource('returns', \App\Http\Controllers\Api\Ecommerce\EcommerceReturnController::class);

        // Order Replacements (Customer / Business)
        Route::get('replacements/policy', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'policy']);
        Route::get('replacements/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'stats']);
        Route::get('replacements/eligibility/{order}', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'eligibility']);
        Route::post('replacements/{id}/messages', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'message']);
        Route::post('replacements/{id}/respond', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'respond']);
        Route::post('replacements/{id}/tracking', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'uploadReturnTracking']);
        Route::post('replacements/{id}/withdraw', [\App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class, 'withdraw']);
        Route::apiResource('replacements', \App\Http\Controllers\Api\Ecommerce\EcommerceReplacementController::class)->except(['update']);
        // Gift cards are a separate balance and are never converted into the wallet (no redeem-to-wallet).
        // User / business panel Gift Cards page (rows = gift card orders + stand-alone cards)
        Route::get('/gift-card-panel', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'index']);
        Route::get('/gift-card-panel/{ref}', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'show'])->where('ref', '[oc]\d+');
        Route::post('/gift-card-panel/{ref}/generate-code', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'generateCode'])->where('ref', '[oc]\d+');
        Route::post('/gift-card-panel/{ref}/approve', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'approve'])->where('ref', '[oc]\d+');
        Route::post('/gift-card-panel/{ref}/decline', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'decline'])->where('ref', '[oc]\d+');
        Route::post('/gift-card-panel/{ref}/void', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'void'])->where('ref', '[oc]\d+');
        Route::post('/gift-card-panel/{ref}/toggle-active', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'toggleActive'])->where('ref', '[oc]\d+');
        Route::post('/gift-card-panel/{ref}/notes', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'addNote'])->where('ref', '[oc]\d+');
        Route::post('/gift-cards/{id}/transfer',[\App\Http\Controllers\Api\Ecommerce\EcommerceGiftCardController::class, 'transfer']);
        Route::post('/gift-card-panel/{ref}/receipt', [\App\Http\Controllers\Api\Ecommerce\GiftCardPanelController::class, 'receipt'])->where('ref', '[oc]\d+')->middleware('throttle:5,1');
        // Customers only read their cards. Issuing and editing are admin actions (/admin/gift-cards).
        Route::apiResource('gift-cards', \App\Http\Controllers\Api\Ecommerce\EcommerceGiftCardController::class)->only(['index', 'show']);
        Route::apiResource('reviews', \App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::class)
            ->except(['index', 'store']);
        Route::get('affiliates/my/referrals', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'myReferrals']);
        Route::get('affiliates/my/commissions', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'myCommissions']);
        Route::get('affiliates/my/link', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'myLink']);
        Route::post('affiliates', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'store']);
        Route::post('affiliate-applications', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'apply']);
        Route::get('affiliates/payouts/summary', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'summary']);
        Route::get('affiliates/my/payouts', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'myPayouts']);
        Route::post('affiliates/payout-method', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'savePayoutMethod']);
        Route::post('affiliates/tax-info', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'saveTaxInfo']);
        Route::post('affiliates/payouts/request', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'requestPayout']);
        Route::post('affiliates/convert-to-wallet', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'convertToWallet']);
        Route::apiResource('affiliates', \App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class)
            ->only(['index', 'show']);
        Route::apiResource('affiliates', \App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class)
            ->only(['update', 'destroy'])
            ->middleware('pin.verified:financial_withdrawal');

        // Order Proofs
        Route::get('/proofs', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'index']);
        Route::get('/orders/{orderId}/proofs', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'getByOrder']);
        Route::get('/proofs/{id}', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'show']);
        Route::get('/proofs/{id}/comments', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'comments']);
        Route::post('/proofs/{id}/comments', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'addComment']);
        Route::post('/proofs/{id}/approve', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'approve']);
        Route::post('/proofs/{id}/reject', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'reject']);
        Route::post('/proofs/{id}/request-revision', [\App\Http\Controllers\Api\Ecommerce\OrderProofController::class, 'requestRevision']);

        // Customer Downloads
        Route::get('/downloads', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'index'])
            ->name('api.v1.ecommerce.downloads.index');
        Route::get('/downloads/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'stats'])
            ->name('api.v1.ecommerce.downloads.stats');
        Route::get('/downloads/bulk-download', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'bulkDownload'])
            ->name('api.v1.ecommerce.downloads.bulk-download');
        Route::get('/downloads/{downloadId}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'show'])
            ->name('api.v1.ecommerce.downloads.show');
        Route::get('/downloads/{downloadId}/preview', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'preview'])
            ->name('api.v1.ecommerce.downloads.preview');
        Route::get('/downloads/{downloadId}/download', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'download'])
            ->name('api.v1.ecommerce.downloads.download');
        Route::post('/downloads/{downloadId}/view', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'markViewed'])
            ->name('api.v1.ecommerce.downloads.view');
        Route::post('/downloads/{downloadId}/print', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'markPrinted'])
            ->name('api.v1.ecommerce.downloads.print');
        Route::post('/downloads/request', [\App\Http\Controllers\Api\Ecommerce\EcommerceDownloadController::class, 'requestFiles'])
            ->name('api.v1.ecommerce.downloads.request');
    });

    // Admin E-Commerce Routes (Auth + Admin Role Required)
    Route::middleware(['central.auth', 'admin.only', 'admin.mfa'])->group(function () {
        // Membership team seats (admin view)
        Route::get('/admin/memberships/{id}/team', [\App\Http\Controllers\Api\Ecommerce\MembershipTeamController::class, 'adminShow'])->whereNumber('id');
        Route::delete('/admin/memberships/{id}/team/{seat}', [\App\Http\Controllers\Api\Ecommerce\MembershipTeamController::class, 'adminRemove'])->whereNumber('id')->whereNumber('seat');

        // File Manager (departments, categories, folders, files, trash)
        Route::prefix('admin/file-manager')->group(function () {
            $c = \App\Http\Controllers\Api\Admin\AdminFileManagerController::class;
            Route::get('/', [$c, 'dashboard']);
            Route::get('/activity', [$c, 'activityIndex']);
            Route::delete('/activity/{id}', [$c, 'activityDestroy'])->whereNumber('id');

            Route::get('/folders', [$c, 'folderIndex']);
            Route::post('/folders/list', [$c, 'folderIndex']); // same as GET, lets a folder password travel in the body
            Route::post('/folders', [$c, 'folderStore']);
            Route::post('/folders/{id}', [$c, 'folderUpdate'])->whereNumber('id'); // multipart-friendly update
            Route::patch('/folders/{id}', [$c, 'folderUpdate'])->whereNumber('id');
            Route::post('/folders/{id}/unlock', [$c, 'folderUnlock'])->whereNumber('id');
            Route::post('/folders/{id}/delete', [$c, 'folderDestroy'])->whereNumber('id');
            Route::delete('/folders/{id}', [$c, 'folderDestroy'])->whereNumber('id');

            Route::get('/files', [$c, 'fileIndex']);
            Route::post('/files/list', [$c, 'fileIndex']);
            Route::post('/files', [$c, 'fileStore']);
            Route::get('/files/{id}', [$c, 'fileShow'])->whereNumber('id');
            Route::patch('/files/{id}', [$c, 'fileUpdate'])->whereNumber('id');
            Route::post('/files/{id}/move', [$c, 'fileMove'])->whereNumber('id');
            Route::post('/files/{id}/copy', [$c, 'fileCopy'])->whereNumber('id');
            Route::match(['get', 'post'], '/files/{id}/download', [$c, 'fileContent'])->whereNumber('id');
            Route::post('/files/{id}/delete', [$c, 'fileDestroy'])->whereNumber('id');
            Route::delete('/files/{id}', [$c, 'fileDestroy'])->whereNumber('id');

            Route::get('/trash', [$c, 'trashIndex']);
            Route::post('/trash/restore', [$c, 'trashRestore']);
            Route::post('/trash/purge', [$c, 'trashPurge']);

            Route::get('/{kind}', [$c, 'taxonomyIndex'])->where('kind', 'departments|categories');
            Route::post('/{kind}', [$c, 'taxonomyStore'])->where('kind', 'departments|categories');
            Route::post('/{kind}/{id}', [$c, 'taxonomyUpdate'])->where('kind', 'departments|categories')->whereNumber('id'); // multipart-friendly update
            Route::delete('/{kind}/{id}', [$c, 'taxonomyDestroy'])->where('kind', 'departments|categories')->whereNumber('id');
        });
        // Orders Management
        Route::get('/admin/orders', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'index']);
        Route::get('/admin/orders/stats', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'stats']);
        Route::get('/admin/orders/{order}', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'show']);
        Route::put('/admin/orders/{order}/status', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'updateStatus']);
        Route::put('/admin/orders/{order}/tracking', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'updateTracking']);
        Route::delete('/admin/orders/{order}', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'destroy']);
        Route::post('/admin/orders/{order}/notes', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'addNote']);
        Route::post('/admin/orders/{order}/activity', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'logActivity']);
        Route::put('/admin/orders/{order}/payment-status', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'updatePaymentStatus']);
        Route::put('/admin/orders/{order}/after-sales-status', [\App\Http\Controllers\Api\Admin\AdminOrderController::class, 'updateAfterSalesStatus']);

        // Reviews Management
        Route::get('/admin/reviews', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'index'])->withoutMiddleware(['admin.mfa']);
        Route::get('/admin/reviews/stats', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'stats'])->withoutMiddleware(['admin.mfa']);
        Route::get('/admin/reviews/{review}', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'show'])->withoutMiddleware(['admin.mfa']);
        Route::put('/admin/reviews/{review}', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'approve'])->withoutMiddleware(['admin.mfa']);
        Route::post('/admin/reviews/{review}/approve', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'approve'])->withoutMiddleware(['admin.mfa']);
        Route::post('/admin/reviews/{review}/reply', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'reply'])->withoutMiddleware(['admin.mfa']);
        Route::delete('/admin/reviews/{review}', [\App\Http\Controllers\Api\Admin\AdminReviewController::class, 'destroy'])->withoutMiddleware(['admin.mfa']);

        // Product Questions Management (Admin)
        Route::get('/admin/product-questions/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'stats']);
        Route::get('/admin/product-questions', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'index']);
        Route::put('/admin/product-questions/{question}/status', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'updateStatus']);
        Route::post('/admin/product-questions/{question}/replies', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'addReply']);
        Route::delete('/admin/product-questions/{question}', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'destroy']);
        Route::get('/admin/product-questions/reports', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'reports']);
        Route::put('/admin/product-questions/reports/{report}', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'updateReport'])->whereNumber('report');
        Route::put('/admin/product-questions/{question}/moderation', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'moderate'])->whereNumber('question');
        Route::put('/admin/product-questions/{question}/replies/{reply}', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'updateReply'])->whereNumber(['question', 'reply']);
        Route::delete('/admin/product-questions/{question}/replies/{reply}', [\App\Http\Controllers\Api\Ecommerce\EcommerceProductQuestionController::class, 'destroyReply'])->whereNumber(['question', 'reply']);

        // Moderation activity log (reviews, Q&A, reported products)
        Route::get('/admin/moderation-logs', [\App\Http\Controllers\Api\Admin\ModerationActivityLogController::class, 'index']);

        // Returns & Refunds Management
        Route::withoutMiddleware(\App\Http\Middleware\AdminOnly::class)->group(function () {
            Route::get('/admin/returns/stats', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'stats']);
            Route::get('/admin/returns', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'index']);
            Route::get('/admin/returns/{return}', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'show']);
            Route::put('/admin/returns/{return}/status', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'updateStatus']);
            Route::post('/admin/returns/{return}/approve', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'approve']);
            Route::post('/admin/returns/{return}/decline', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'decline']);
            Route::post('/admin/returns/{return}/receive', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'markReceived']);
            Route::post('/admin/returns/{return}/inspect', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'recordInspection']);
            Route::post('/admin/returns/{return}/request-info', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'requestInfo']);
            Route::put('/admin/returns/{return}/note', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'updateNote']);
        });

        // Order Intakes Management
        Route::get('/admin/order-intakes', [\App\Http\Controllers\Api\Admin\AdminOrderIntakeController::class, 'index']);
        Route::post('/admin/order-intakes', [\App\Http\Controllers\Api\Admin\AdminOrderIntakeController::class, 'store']);
        Route::get('/admin/order-intakes/options', [\App\Http\Controllers\Api\Admin\AdminOrderIntakeController::class, 'options']);
        Route::get('/admin/order-intakes/{id}', [\App\Http\Controllers\Api\Admin\AdminOrderIntakeController::class, 'show']);
        Route::put('/admin/order-intakes/{id}', [\App\Http\Controllers\Api\Admin\AdminOrderIntakeController::class, 'update']);
        Route::delete('/admin/order-intakes/{id}', [\App\Http\Controllers\Api\Admin\AdminOrderIntakeController::class, 'destroy']);

        // Replacements Management
        Route::withoutMiddleware(\App\Http\Middleware\AdminOnly::class)->group(function () {
            Route::get('/admin/replacements/settings', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'getSettings']);
            Route::post('/admin/replacements/settings', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'saveSettings']);
            Route::get('/admin/replacements/exceptions', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'exceptions']);
            Route::post('/admin/replacements/exceptions', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'grantException']);
            Route::get('/admin/replacements/stats', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'stats']);
            Route::get('/admin/replacements', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'index']);
            Route::get('/admin/replacements/{id}', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'show']);
            Route::post('/admin/replacements/{id}/review', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'startReview']);
            Route::post('/admin/replacements/{id}/approve', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'approve']);
            Route::post('/admin/replacements/{id}/confirm-return-received', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'confirmReturnReceived']);
            Route::post('/admin/replacements/{id}/decline', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'decline']);
            Route::post('/admin/replacements/{id}/request-details', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'requestDetails']);
            Route::post('/admin/replacements/{id}/escalate', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'escalate']);
            Route::post('/admin/replacements/{id}/return-to-review', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'returnToReview']);
            Route::post('/admin/replacements/{id}/verify-address', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'verifyAddress']);
            Route::post('/admin/replacements/{id}/shipping-fee', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'shippingFee']);
            Route::post('/admin/replacements/{id}/advance', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'advance']);
            Route::post('/admin/replacements/{id}/account-flag', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'accountFlag']);
            Route::post('/admin/replacements/{id}/ship', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'ship']);
            Route::post('/admin/replacements/{id}/complete', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'complete']);
            Route::post('/admin/replacements/{id}/messages', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'sendMessage']);
            Route::put('/admin/replacements/{id}/note', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'updateNote']);
            Route::post('/admin/replacements/{id}/supporting-docs', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'uploadSupportingDocs']);
            Route::delete('/admin/replacements/{id}', [\App\Http\Controllers\Api\Admin\AdminReplacementController::class, 'destroy']);
        });

        // Dedicated Refunds Routes
        Route::withoutMiddleware(\App\Http\Middleware\AdminOnly::class)->group(function () {
            Route::get('/admin/refunds/stats', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'stats']);
            Route::get('/admin/refunds/settings', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'getSettings']);
            Route::post('/admin/refunds/settings', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'saveSettings']);
            Route::get('/admin/refunds', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'index']);
            Route::get('/admin/refunds/{return}', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'show']);
            Route::put('/admin/refunds/{return}/status', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'updateStatus']);
            Route::post('/admin/refunds/{return}/approve', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'approve']);
            Route::post('/admin/refunds/{return}/decline', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'decline']);
            Route::post('/admin/refunds/{return}/receive', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'markReceived']);
            Route::post('/admin/refunds/{return}/inspect', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'recordInspection']);
            Route::post('/admin/refunds/{return}/request-info', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'requestInfo']);
            Route::post('/admin/refunds/{return}/cancellation/accept', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'acceptCancellation']);
            Route::post('/admin/refunds/{return}/cancellation/decline', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'declineCancellation']);
            Route::put('/admin/refunds/{return}/note', [\App\Http\Controllers\Api\Admin\AdminReturnController::class, 'updateNote']);
        });

        // Quotations Management
        Route::get('/admin/quotations', [\App\Http\Controllers\Api\Admin\AdminQuotationController::class, 'index']);
        Route::get('/admin/quotations/{quotation}', [\App\Http\Controllers\Api\Admin\AdminQuotationController::class, 'show']);
        Route::put('/admin/quotations/{quotation}/status', [\App\Http\Controllers\Api\Admin\AdminQuotationController::class, 'updateStatus']);
        Route::post('/admin/quotations/{quotation}/send-quote', [\App\Http\Controllers\Api\Admin\AdminQuotationController::class, 'sendQuote']);

        // Support Tickets Management
        Route::get('/admin/tickets', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'index']);
        Route::post('/admin/tickets', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'store']);
        Route::get('/admin/tickets/agents', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'agents']);
        Route::get('/admin/tickets/{ticket}', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'show']);
        Route::put('/admin/tickets/{ticket}', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'update']);
        Route::put('/admin/tickets/{ticket}/status', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'updateStatus']);
        Route::post('/admin/tickets/{ticket}/reply', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'addReply']);
        Route::post('/admin/tickets/{ticket}/attachments', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'uploadAttachment']);
        Route::post('/admin/tickets/{ticket}/notes', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'addNote']);
        Route::post('/admin/tickets/{ticket}/close', [\App\Http\Controllers\Api\Admin\AdminTicketController::class, 'close']);

        // Messages Management
        Route::get('/admin/conversations', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'index']);
        Route::get('/admin/conversations/sync', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'sync']);
        Route::get('/admin/conversations/options', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'options']);
        Route::get('/admin/conversations/recipients', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'recipients']);
        Route::post('/admin/conversations', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'store']);
        Route::get('/admin/conversations/{conversation}', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'show']);
        Route::post('/admin/conversations/{conversation}/messages', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'addMessage']);
        Route::put('/admin/conversations/{conversation}/status', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'updateStatus']);
        Route::put('/admin/conversations/{conversation}/category', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'updateCategory']);
        Route::put('/admin/conversations/{conversation}/priority', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'updatePriority']);
        Route::put('/admin/conversations/{conversation}/assignment', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'assign']);
        Route::post('/admin/conversations/{conversation}/notes', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'addNote']);
        Route::delete('/admin/conversations/{conversation}', [\App\Http\Controllers\Api\Admin\AdminConversationController::class, 'destroy']);

        // Wallet Management
        Route::get('/admin/wallet', [\App\Http\Controllers\Api\Admin\AdminWalletController::class, 'index']);
        Route::get('/admin/wallet/{user}', [\App\Http\Controllers\Api\Admin\AdminWalletController::class, 'getUserWallet']);
        Route::post('/admin/wallet/{user}/credit', [\App\Http\Controllers\Api\Admin\AdminWalletController::class, 'creditWallet']);
        Route::post('/admin/wallet/{user}/debit', [\App\Http\Controllers\Api\Admin\AdminWalletController::class, 'debitWallet']);

        // Global Attributes Management
        Route::post('admin/attributes/upload-image', [\App\Http\Controllers\Api\Admin\AdminAttributeController::class, 'uploadImage']);
        Route::apiResource('admin/attributes', \App\Http\Controllers\Api\Admin\AdminAttributeController::class)
            ->names('ecommerce.admin.attributes');
        Route::apiResource('admin/delivery-times', \App\Http\Controllers\Api\Admin\DeliveryTimeController::class)
            ->names('ecommerce.admin.delivery-times');
        Route::post('admin/delivery-times/reorder', [\App\Http\Controllers\Api\Admin\DeliveryTimeController::class, 'reorder']);
        Route::post('admin/delivery-times/settings', [\App\Http\Controllers\Api\Admin\DeliveryTimeController::class, 'saveSettings']);
        Route::get('admin/delivery-settings', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getDeliverySettings']);
        Route::post('admin/delivery-settings', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveDeliverySettings']);
        Route::apiResource('admin/pickup-locations', \App\Http\Controllers\Api\Admin\StorePickupLocationController::class)
            ->names('ecommerce.admin.pickup-locations');
        Route::apiResource('admin/store-pickup-locations', \App\Http\Controllers\Api\Admin\StorePickupLocationController::class)
            ->names('ecommerce.admin.store-pickup-locations');

        // Disputes Management
        // Disputes Management page + Dispute Details popup (2026-12-16 mockups)
        Route::get('/admin/dispute-cases', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'index']);
        Route::get('/admin/dispute-cases/options', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'options']);
        Route::get('/admin/dispute-cases/{id}', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'show']);
        Route::patch('/admin/dispute-cases/{id}/status', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'updateStatus']);
        Route::post('/admin/dispute-cases/{id}/messages', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'storeMessage']);
        Route::post('/admin/dispute-cases/{id}/resolution', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'saveResolution']);
        Route::delete('/admin/dispute-cases/{id}', [\App\Http\Controllers\Api\Admin\AdminDisputeController::class, 'destroy']);
        Route::get('/admin/disputes', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class, 'index']);
        Route::get('/admin/disputes/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class, 'show']);
        Route::put('/admin/disputes/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class, 'update']);
        Route::delete('/admin/disputes/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeController::class, 'destroy']);
        Route::get('/admin/disputes/{id}/messages', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeMessageController::class, 'index']);
        Route::post('/admin/disputes/{id}/messages', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeMessageController::class, 'store']);
        Route::get('/admin/dispute-types', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'adminIndex']);
        Route::post('/admin/dispute-types', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'store']);
        Route::get('/admin/dispute-types/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'show']);
        Route::put('/admin/dispute-types/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'update']);
        Route::delete('/admin/dispute-types/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'destroy']);
        Route::patch('/admin/dispute-types/{id}/toggle-status', [\App\Http\Controllers\Api\Ecommerce\EcommerceDisputeTypeController::class, 'toggleStatus']);

        // Memberships Management
        Route::get('/admin/memberships', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'index']);
        Route::get('/admin/membership-transactions', [\App\Http\Controllers\Api\Admin\AdminMembershipTransactionController::class, 'index']);
        Route::post('/admin/membership-transactions/{id}/resend-receipt', [\App\Http\Controllers\Api\Admin\AdminMembershipTransactionController::class, 'resendReceipt']);
        Route::post('/admin/membership-transactions/{id}/{action}', [\App\Http\Controllers\Api\Admin\AdminMembershipTransactionController::class, 'action'])
            ->where('action', 'refund|void|cancel|note|log');
        Route::get('/admin/membership-transactions/{id}/receipt', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminReceipt']);
        Route::get('/admin/membership-audit-logs', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminAuditLogs']);
        Route::get('/admin/memberships/stats', [\App\Http\Controllers\Api\Admin\AdminMembershipInsightsController::class, 'stats']);
        Route::get('/admin/memberships/status-reasons', [\App\Http\Controllers\Api\Admin\AdminMembershipStatusController::class, 'reasons']);
        Route::get('/admin/memberships/{id}/status-record', [\App\Http\Controllers\Api\Admin\AdminMembershipStatusController::class, 'record'])->whereNumber('id');
        Route::post('/admin/memberships/{id}/reactivate', [\App\Http\Controllers\Api\Admin\AdminMembershipStatusController::class, 'reactivate'])->whereNumber('id');
        Route::get('/admin/memberships/{id}/activity', [\App\Http\Controllers\Api\Admin\AdminMembershipInsightsController::class, 'activity']);
        Route::post('/admin/memberships/{id}/ban', [\App\Http\Controllers\Api\Admin\AdminMembershipInsightsController::class, 'ban']);
        Route::get('/admin/memberships/{id}/contact',[\App\Http\Controllers\Api\Admin\AdminMembershipMessageController::class, 'contact']);
        Route::post('/admin/memberships/{id}/message', [\App\Http\Controllers\Api\Admin\AdminMembershipMessageController::class, 'send']);
        Route::get('/admin/memberships/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'show']);
        Route::put('/admin/memberships/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminUpdate']);
        Route::post('/admin/memberships/{id}/cancel', [\App\Http\Controllers\Api\Admin\AdminMembershipCancellationController::class, 'cancel']);
        Route::post('/admin/memberships/{id}/deactivate', [\App\Http\Controllers\Api\Admin\AdminMembershipDeactivationController::class, 'deactivate']);
        Route::post('/admin/memberships/{id}/pause', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminPause']);
        Route::post('/admin/memberships/{id}/resume', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminResume']);
        Route::post('/admin/memberships/{id}/change-plan', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminChangePlan']);
        Route::post('/admin/memberships/{id}/upgrade', [\App\Http\Controllers\Api\Ecommerce\EcommerceMembershipController::class, 'adminUpgrade']);
        // Admin delete of a member's membership (the old target cancelled the admin's own membership).
        Route::delete('/admin/memberships/{id}', [\App\Http\Controllers\Api\Admin\AdminMembershipInsightsController::class, 'destroy']);

        // Admin Downloads Management
        Route::get('/admin/downloads', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'index']);
        Route::get('/admin/downloads/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'stats']);
        Route::get('/admin/downloads/users', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'users']);
        Route::post('/admin/downloads', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'store']);
        Route::delete('/admin/downloads/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'destroy']);
        Route::match(['get', 'post'], '/admin/downloads/settings', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'settings']);
        Route::get('/admin/downloads/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'show'])->whereNumber('id');
        Route::get('/admin/downloads/{id}/logs', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'logs'])->whereNumber('id');
        Route::post('/admin/downloads/{id}/expiry', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'updateExpiry'])->whereNumber('id');
        Route::post('/admin/downloads/{id}/replace', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'replace'])->whereNumber('id');
        Route::post('/admin/downloads/{id}/status', [\App\Http\Controllers\Api\Ecommerce\EcommerceAdminDownloadController::class, 'updateStatus'])->whereNumber('id');

        // Aliases for Customers & Businesses under ecommerce prefix
        Route::get('/admin/customers', [\App\Http\Controllers\Api\Admin\UserController::class, 'customers']);
        Route::get('/admin/business-users', [\App\Http\Controllers\Api\Admin\UserController::class, 'businessUsers']);

        // Affiliates Management
        Route::get('/admin/affiliates', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'index']);
        Route::get('/admin/affiliate-settings', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'getSettings']);
        Route::post('/admin/affiliate-settings', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'updateSettings']);
        Route::get('/admin/referrals', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'referralsList']);
        Route::get('/admin/referral-commissions', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'referralCommissionsList']);
        Route::get('/admin/referral-commissions/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'getCommissionDetails']);
        Route::post('/admin/referral-commissions/{id}/payout', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'payout']);
        Route::post('/admin/referral-commissions/{id}/approve', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'approveCommission']);
        Route::post('/admin/referral-commissions/{id}/decline', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'declineCommission']);
        Route::post('/admin/referral-commissions/bulk', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'bulkCommissionAction']);
        Route::post('/admin/referral-commissions/{id}/reverse', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'reverseCommission']);
        Route::post('/admin/affiliate-payouts/{id}/reverse', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'reversePayout']);
        Route::get('/admin/affiliate-payouts/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'stats']);
        Route::get('/admin/affiliate-payouts', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'index']);
        Route::post('/admin/affiliate-payouts', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'store']);
        Route::post('/admin/affiliate-payouts/{id}/approve', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'approve']);
        Route::post('/admin/affiliate-payouts/{id}/paid', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'markPaid']);
        Route::post('/admin/affiliate-payouts/{id}/reject', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'reject']);
        Route::post('/admin/affiliate-payouts/{id}/send-receipt', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'sendReceipt']);
        Route::get('/admin/affiliates/stats', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'getStats']);
        Route::post('/admin/affiliates/{id}/notify-payout-method', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class, 'notifyAddPayoutMethod']);
        Route::get('/admin/affiliates/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'show']);
        Route::put('/admin/affiliates/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'update']);
        Route::post('/admin/affiliates/{id}/status', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'updateStatus']);
        Route::delete('/admin/affiliates/{id}', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'destroy']);


        // Affiliate Applications Management
        Route::get('/admin/affiliate-applications', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'applicationsList']);
        Route::post('/admin/affiliate-applications/{id}/approve', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'approveApplication']);
        Route::post('/admin/affiliate-applications/{id}/reject', [\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliateController::class, 'rejectApplication']);

        // Per-order payment split (order / shipping / turnaround / tip / donations)
    Route::get('/admin/order-transactions', [\App\Http\Controllers\Api\Admin\OrderTransactionController::class, 'index']);

    // Shipping Methods
        Route::get('/admin/shipping-methods', [\App\Http\Controllers\Api\Admin\ShippingMethodController::class, 'index']);
        Route::post('/admin/shipping-methods', [\App\Http\Controllers\Api\Admin\ShippingMethodController::class, 'store']);
        Route::put('/admin/shipping-methods/{id}', [\App\Http\Controllers\Api\Admin\ShippingMethodController::class, 'update']);
        Route::delete('/admin/shipping-methods/{id}', [\App\Http\Controllers\Api\Admin\ShippingMethodController::class, 'destroy']);

        // Carrier Shipping Management (Carriers, Services, Packages, Locations, Live Rates)
        Route::get('/admin/shipping/carriers', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'getCarriers']);
        Route::put('/admin/shipping/carriers/{id}', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'updateCarrier']);
        Route::post('/admin/shipping/carriers/{id}/test', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'testCarrierConnection']);

        Route::get('/admin/shipping/services', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'getServices']);
        Route::post('/admin/shipping/services/refresh', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'refreshServices']);
        Route::put('/admin/shipping/services/{id}', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'updateService']);

        Route::get('/admin/shipping/packages', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'getPackages']);
        Route::post('/admin/shipping/packages', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'createPackage']);
        Route::put('/admin/shipping/packages/{id}', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'updatePackage']);
        Route::delete('/admin/shipping/packages/{id}', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'deletePackage']);

        Route::get('/admin/shipping/locations', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'getShipFromLocations']);
        Route::post('/admin/shipping/locations', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'createShipFromLocation']);
        Route::put('/admin/shipping/locations/{id}', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'updateShipFromLocation']);
        Route::delete('/admin/shipping/locations/{id}', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'deleteShipFromLocation']);
        Route::post('/admin/shipping/locations/{id}/set-default', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'setDefaultLocation']);

        Route::get('/admin/shipping/rate-settings', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'getRateSettings']);
        Route::put('/admin/shipping/rate-settings', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'updateRateSettings']);

        Route::post('/admin/shipping/calculate-rates', [\App\Http\Controllers\Api\Admin\AdminShippingManagerController::class, 'calculateRates']);

        // Tax Rates Configuration
        Route::get('/admin/tax-rates', [\App\Http\Controllers\Api\Admin\TaxRateController::class, 'index']);
        Route::post('/admin/tax-rates', [\App\Http\Controllers\Api\Admin\TaxRateController::class, 'store']);
        Route::put('/admin/tax-rates/{id}', [\App\Http\Controllers\Api\Admin\TaxRateController::class, 'update']);
        Route::delete('/admin/tax-rates/{id}', [\App\Http\Controllers\Api\Admin\TaxRateController::class, 'destroy']);
        Route::get('/admin/tax-settings', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTaxSettings']);
        Route::post('/admin/tax-settings', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveTaxSettings']);

        // Deals Management
        Route::get('/admin/deals', [\App\Http\Controllers\Api\Admin\DealController::class, 'index']);
        Route::post('/admin/deals', [\App\Http\Controllers\Api\Admin\DealController::class, 'store']);
        Route::post('/admin/deals/upload-banner', [\App\Http\Controllers\Api\Admin\DealController::class, 'uploadBanner']);
        Route::get('/admin/deals/product-defaults/{productId}', [\App\Http\Controllers\Api\Admin\DealController::class, 'productDefaults'])->whereNumber('productId');
        Route::get('/admin/deals/{id}', [\App\Http\Controllers\Api\Admin\DealController::class, 'show'])->whereNumber('id');
        Route::put('/admin/deals/{id}', [\App\Http\Controllers\Api\Admin\DealController::class, 'update'])->whereNumber('id');
        Route::patch('/admin/deals/{id}/status', [\App\Http\Controllers\Api\Admin\DealController::class, 'updateStatus'])->whereNumber('id');
        Route::post('/admin/deals/{id}/duplicate', [\App\Http\Controllers\Api\Admin\DealController::class, 'duplicate'])->whereNumber('id');
        Route::delete('/admin/deals/{id}', [\App\Http\Controllers\Api\Admin\DealController::class, 'destroy'])->whereNumber('id');

        // Coupons Management
        Route::get('admin/coupons/{coupon}/redemptions', [\App\Http\Controllers\Api\Admin\EcommerceCouponController::class, 'redemptions']);
        Route::apiResource('admin/coupons', \App\Http\Controllers\Api\Admin\EcommerceCouponController::class)
            ->names('ecommerce.admin.coupons');

        // Loyalty Points Settings & Admin Controls
        Route::get('/admin/loyalty-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getLoyalty']);
        Route::post('/admin/loyalty-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveLoyalty']);
        Route::post('/admin/loyalty-config/adjust-points', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'adjustPoints']);
        Route::get('/admin/loyalty-config/transactions', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTransactions']);
        Route::post('/admin/loyalty-config/lock-user', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'lockUser']);
        Route::post('/admin/loyalty-config/transfer-points', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'transferPoints']);
        Route::post('/admin/loyalty-config/reset-balance', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'resetBalance']);
        Route::post('/admin/loyalty-config/release-order/{order}', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'releaseOrderPoints']);
        Route::post('/admin/loyalty-config/photo-bonus', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'awardPhotoBonus']);
        Route::get('/admin/loyalty-config/audit-logs', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getLoyaltyAuditLogs']);

        // Charity / Donation Settings & Management
        Route::get('/admin/charity-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getCharity']);
        Route::post('/admin/charity-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveCharity']);
        Route::post('/admin/charity-config/upload-icon', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'uploadIcon']);
        Route::get('/admin/charities', [\App\Http\Controllers\Api\Admin\CharityController::class, 'index']);
        Route::post('/admin/charities', [\App\Http\Controllers\Api\Admin\CharityController::class, 'store']);
        Route::get('/admin/charities/{id}', [\App\Http\Controllers\Api\Admin\CharityController::class, 'show']);
        Route::get('/admin/charities/{id}/history', [\App\Http\Controllers\Api\Admin\CharityController::class, 'history']);
        Route::put('/admin/charities/{id}', [\App\Http\Controllers\Api\Admin\CharityController::class, 'update']);
        Route::delete('/admin/charities/{id}', [\App\Http\Controllers\Api\Admin\CharityController::class, 'destroy']);
        Route::patch('/admin/charities/{id}/status', [\App\Http\Controllers\Api\Admin\CharityController::class, 'toggleStatus']);

        // Donations Transactions & Payouts Management
        Route::get('/admin/donations', [\App\Http\Controllers\Api\Admin\DonationController::class, 'index']);
        Route::post('/admin/donations/{id}/reverse', [\App\Http\Controllers\Api\Admin\DonationController::class, 'reverse']);
        Route::post('/admin/donations/{id}/send-receipt', [\App\Http\Controllers\Api\Admin\DonationController::class, 'sendReceipt']);
        Route::get('/admin/donation-payouts', [\App\Http\Controllers\Api\Admin\DonationPayoutController::class, 'index']);
        Route::post('/admin/donation-payouts', [\App\Http\Controllers\Api\Admin\DonationPayoutController::class, 'store']);
        Route::post('/admin/donation-payouts/{id}/complete', [\App\Http\Controllers\Api\Admin\DonationPayoutController::class, 'complete']);
        Route::post('/admin/donation-payouts/{id}/cancel', [\App\Http\Controllers\Api\Admin\DonationPayoutController::class, 'cancel']);

        // Tips Settings
        Route::get('/admin/tips-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTips']);
        Route::post('/admin/tips-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveTips']);

        // Packaging Settings
        Route::get('/admin/packaging-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getPackaging']);
        Route::post('/admin/packaging-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'savePackaging']);

        // Turnaround Settings
        Route::get('/admin/turnaround-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTurnaround']);
        Route::post('/admin/turnaround-config', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveTurnaround']);
        Route::get('/admin/turnaround-times', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'getTurnaround']);
        Route::post('/admin/turnaround-times', [\App\Http\Controllers\Api\Admin\EcommerceConfigController::class, 'saveTurnaround']);
    });

});
