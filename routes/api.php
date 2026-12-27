<?php

use App\Http\Controllers\Api\V1\AdminOperationalSettingsController;
use App\Http\Controllers\Api\V1\AdminFryingPlanningController;
use App\Http\Controllers\Api\V1\AdminOrderTagController;
use App\Http\Controllers\Api\V1\AdminPlanningSlotCapacityController;
use App\Http\Controllers\Api\V1\AdminPreparationCapacityController;
use App\Http\Controllers\Api\V1\AppTesterController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ContentHomeController;
use App\Http\Controllers\Api\V1\CustomerAdminController;
use App\Http\Controllers\Api\V1\CustomerSearchController;
use App\Http\Controllers\Api\V1\CouponController;
use App\Http\Controllers\Api\V1\FlavorController;
use App\Http\Controllers\Api\V1\GoogleReviewsController;
use App\Http\Controllers\Api\V1\LgpdController;
use App\Http\Controllers\Api\V1\LoyaltyBonusController;
use App\Http\Controllers\Api\V1\LoyaltyController;
use App\Http\Controllers\Api\V1\LoyaltyRewardController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderAdminController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PartnerCampaignValidationController;
use App\Http\Controllers\Api\V1\PartnerController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PromotionController;
use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\UploadController;
use App\Http\Controllers\Api\V1\UrbanCampaignController;
use App\Http\Controllers\Api\V1\UserAdminController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserCouponAdminController;
use App\Http\Controllers\Api\V1\UserCouponController;
use App\Http\Controllers\Api\V1\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('testers', [AppTesterController::class, 'store']);
    Route::get('lgpd/terms', [LgpdController::class, 'terms']);
    Route::prefix('public')->group(function () {
        Route::get('partners', [PartnerController::class, 'publicIndex']);
        Route::get('partners/{partner}', [PartnerController::class, 'publicShow']);
        Route::get('urban-campaign/qr-codes/{code}', [UrbanCampaignController::class, 'show']);
        Route::post('urban-campaign/answers', [UrbanCampaignController::class, 'answer']);
        Route::post('urban-campaign/claims', [UrbanCampaignController::class, 'claim']);
    });
    Route::prefix('auth')->group(function () {
        Route::post('forgot-password', [PasswordResetController::class, 'forgot'])
            ->middleware('throttle:password-reset-forgot');
        Route::post('verify-otp', [PasswordResetController::class, 'verifyOtp'])
            ->middleware('throttle:password-reset-otp');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])
            ->middleware('throttle:password-reset-token');
    });
    Route::get('stores', [StoreController::class, 'index']);
    Route::get('google-reviews', [GoogleReviewsController::class, 'index']);
    Route::post('webhooks/whatsapp/messages', [WhatsAppWebhookController::class, 'store']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('orders/settings', [OrderController::class, 'settings']);
        Route::get('orders/availability/dates', [OrderController::class, 'availabilityDates']);
        Route::get('orders/availability/hours', [OrderController::class, 'availabilityHours']);
        Route::get('orders/availability/minutes', [OrderController::class, 'availabilityMinutes']);
        Route::get('orders/availability/slots', [OrderController::class, 'availabilitySlots']);
        Route::post('orders/availability/frying', [OrderController::class, 'fryingAvailability']);
        Route::get('orders/customers/search', CustomerSearchController::class)
            ->middleware('can:orders.create');
        Route::get('admin/customers', [CustomerAdminController::class, 'index'])
            ->middleware('can:customers.view');
        Route::get('admin/customers/{user}', [CustomerAdminController::class, 'show'])
            ->middleware('can:customers.view');
        Route::put('admin/customers/{user}', [CustomerAdminController::class, 'update'])
            ->middleware('can:customers.view');
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('auth/refresh', [AuthController::class, 'refresh']);

        Route::put('user', [UserController::class, 'update']);

        // Public data
        Route::get('categories', [CategoryController::class, 'index']);
        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/{product}', [ProductController::class, 'show']);
        Route::get('promotions', [PromotionController::class, 'index']);
        Route::get('coupons', [CouponController::class, 'index']);
        Route::get('partners', [PartnerController::class, 'index']);
        Route::get('partners/{partner}', [PartnerController::class, 'show']);
        Route::get('content-home', [ContentHomeController::class, 'index']);
        Route::get('flavors', [FlavorController::class, 'index']);

        Route::middleware('can:planning.view')->group(function () {
            Route::get('admin/orders/daily', [OrderAdminController::class, 'daily']);
            Route::get('admin/orders/weekly', [OrderAdminController::class, 'weekly']);
            Route::get('admin/orders/period', [OrderAdminController::class, 'period']);
            Route::get('admin/frying-planning', [AdminFryingPlanningController::class, 'show']);
            Route::post('admin/frying-planning/alarms', [AdminFryingPlanningController::class, 'registerAlarms']);
            Route::post('admin/frying-planning/reprocess', [AdminFryingPlanningController::class, 'reprocess']);
        });

        Route::patch('admin/orders/{order}/status', [OrderAdminController::class, 'updateStatus'])
            ->middleware('can:planning.view');

        // Admin protected
        Route::middleware('can:manage')->group(function () {
            Route::get('admin/planning/slot-capacities', [AdminPlanningSlotCapacityController::class, 'show']);
            Route::put('admin/planning/slot-capacities', [AdminPlanningSlotCapacityController::class, 'update']);
            Route::get('admin/planning/operational-rules', [AdminPlanningSlotCapacityController::class, 'showRules']);
            Route::put('admin/planning/operational-rules', [AdminPlanningSlotCapacityController::class, 'updateRules']);
            Route::get('admin/settings/operational', [AdminOperationalSettingsController::class, 'show']);
            Route::put('admin/settings/operational', [AdminOperationalSettingsController::class, 'update']);
            Route::post('admin/settings/operational/reset', [AdminOperationalSettingsController::class, 'reset']);
            Route::get('admin/settings/operational/preparation-capacity', [AdminPreparationCapacityController::class, 'show']);
            Route::put('admin/settings/operational/preparation-capacity', [AdminPreparationCapacityController::class, 'update']);
            Route::post('admin/settings/operational/preparation-capacity/slots', [AdminPreparationCapacityController::class, 'storeSlot']);
            Route::put('admin/settings/operational/preparation-capacity/slots/{slot}', [AdminPreparationCapacityController::class, 'updateSlot']);
            Route::delete('admin/settings/operational/preparation-capacity/slots/{slot}', [AdminPreparationCapacityController::class, 'destroySlot']);
            Route::post('admin/settings/operational/preparation-capacity/times', [AdminPreparationCapacityController::class, 'storeProductTime']);
            Route::put('admin/settings/operational/preparation-capacity/times/{setting}', [AdminPreparationCapacityController::class, 'updateProductTime']);
            Route::delete('admin/settings/operational/preparation-capacity/times/{setting}', [AdminPreparationCapacityController::class, 'destroyProductTime']);
            Route::post('admin/settings/test-whatsapp', [AdminOperationalSettingsController::class, 'testWhatsApp']);
            Route::get('admin/order-tags', [AdminOrderTagController::class, 'index']);
            Route::post('admin/order-tags', [AdminOrderTagController::class, 'store']);
            Route::put('admin/order-tags/{orderTag}', [AdminOrderTagController::class, 'update']);
            Route::get('admin/orders', [OrderAdminController::class, 'index']);
            Route::get('admin/orders/{order}', [OrderAdminController::class, 'show']);
            Route::patch('admin/orders/{order}', [OrderAdminController::class, 'update']);
            Route::post('admin/orders/{order}/whatsapp-message', [OrderAdminController::class, 'resendWhatsAppMessage']);
            Route::post('admin/orders/{order}/partial-withdrawals', [OrderAdminController::class, 'storePartialWithdrawal']);
            Route::post('admin/orders/{order}/partial-withdrawals/availability', [OrderAdminController::class, 'partialWithdrawalAvailability']);

            Route::get('admin/users', [UserAdminController::class, 'index']);
            Route::get('admin/users/{user}', [UserAdminController::class, 'show']);
            Route::put('admin/users/{user}', [UserAdminController::class, 'update']);

            Route::apiResource('products', ProductController::class)->except(['index', 'show']);
            Route::apiResource('promotions', PromotionController::class)->except(['index', 'show']);
            Route::apiResource('coupons', CouponController::class)->except(['index', 'show']);
            Route::apiResource('user-coupons', UserCouponAdminController::class);
            Route::post('upload', [UploadController::class, 'store']);
            Route::post('notifications/send', [NotificationController::class, 'send']);
            Route::post('loyalty/earn', [LoyaltyController::class, 'earn']);
            Route::get('settings', [SettingController::class, 'index']);
            Route::get('settings/{key}', [SettingController::class, 'show']);
            Route::put('settings/{key}', [SettingController::class, 'update']);
        });

        // Cliente
        Route::get('my-coupons', [UserCouponController::class, 'index']);
        Route::post('my-coupons', [UserCouponController::class, 'store']);
        Route::delete('my-coupons/{coupon}', [UserCouponController::class, 'destroy']);
        Route::post('partner-campaigns/validate', [PartnerCampaignValidationController::class, 'store']);
        Route::post('notifications/register', [NotificationController::class, 'registerToken']);

        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{order}', [OrderController::class, 'show']);
        Route::post('orders', [OrderController::class, 'store']);
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel']);

        Route::get('loyalty/status', [LoyaltyController::class, 'status']);
        Route::get('loyalty/summary', [LoyaltyController::class, 'summary']);
        Route::get('loyalty/transactions', [LoyaltyController::class, 'transactions']);
        Route::get('loyalty/rewards', [LoyaltyRewardController::class, 'index']);
        Route::post('loyalty/rewards/{loyaltyReward}/redeem', [LoyaltyRewardController::class, 'redeem']);
        Route::post('/loyalty/welcome-bonus', [LoyaltyBonusController::class, 'claim']);

    });
});
