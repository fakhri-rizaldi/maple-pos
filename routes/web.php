<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceReportController;
use App\Http\Controllers\Auth\ChoosePinController;
use App\Http\Controllers\Auth\PinLoginController;
use App\Http\Controllers\BannerController;
use App\Http\Controllers\BillReceiptsController;
use App\Http\Controllers\BundleController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FavouriteController;
use App\Http\Controllers\GoodsReceiptController;
use App\Http\Controllers\Guest\FeedbackController;
use App\Http\Controllers\Guest\GuestOrderController;
use App\Http\Controllers\IngredientController;
use App\Http\Controllers\InsightController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MenuDiscountController;
use App\Http\Controllers\MenuItemController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationSettingController;
use App\Http\Controllers\OperatingCostController;
use App\Http\Controllers\OpnameController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderHistoryController;
use App\Http\Controllers\ParameterController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\QzController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\SalesReportController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SharedReplacementController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\ShiftLogController;
use App\Http\Controllers\StockHistoryController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TableController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WasteController;
use App\Http\Middleware\EnsurePinIsOwn;
use App\Http\Middleware\EnsureUserCanSignIn;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;

Route::redirect('/', '/login')->name('home');

// Component catalog for developers; never exposed in production.
if (app()->environment(['local', 'testing'])) {
    Route::inertia('dev/kit', 'dev/kit')->name('dev.kit');
}

Route::middleware('guest')->group(function () {
    Route::get('login', [PinLoginController::class, 'create'])->name('login');
    Route::post('login', [PinLoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

// Order TV: no login, the shared token in the URL is the only key (wrong or missing = 404).
Route::get('queue', QueueController::class)->middleware('throttle:60,1')->name('queue.index');
// Uploaded media through the app, so the R2 bucket stays private (MEDIA_DISK=s3 without a public MEDIA_URL).
Route::get('media/{path}', MediaController::class)->where('path', '.*')->middleware('throttle:600,1')->name('media');
Route::get('manifest.webmanifest', ManifestController::class)->name('manifest');

// Guest QR ordering: the table token is the only identity; unknown or inactive tokens are 404.
Route::prefix('t/{token}')->controller(GuestOrderController::class)->group(function () {
    Route::middleware('throttle:guest-view')->group(function () {
        Route::get('/', 'menu')->name('guest.menu');
        Route::get('orders/{order}', 'show')->name('guest.order');
    });
    Route::post('orders', 'store')->middleware('throttle:guest-order')->name('guest.orders.store');
});

// Feedback after paying: the unguessable token in the link is the only key. Guests share the wifi IP, so the budget is per token and IP like the rest.
Route::prefix('f/{token}')->controller(FeedbackController::class)->group(function () {
    Route::get('/', 'show')->middleware('throttle:guest-view')->name('guest.feedback');
    Route::post('/', 'store')->middleware('throttle:guest-order')->name('guest.feedback.store');
});

Route::post('logout', [PinLoginController::class, 'destroy'])->middleware('auth')->name('logout');

// The only pages open to a user who must still choose their own PIN (plus logout above).
Route::middleware(['auth', EnsureUserCanSignIn::class])->group(function () {
    Route::get('choose-pin', [ChoosePinController::class, 'create'])->name('pin.choose');
    Route::post('choose-pin', [ChoosePinController::class, 'store'])->middleware('throttle:10,1')->name('pin.choose.store');
});

Route::middleware(['auth', EnsureUserCanSignIn::class, EnsurePinIsOwn::class])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    // Everyone clocks themselves in and out; only staff.shifts fixes someone's times.
    Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn'])->name('attendance.clock-in');
    Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut'])->name('attendance.clock-out');
    Route::post('attendances', [AttendanceController::class, 'add'])->middleware('can:staff.shifts')->name('attendances.add');
    Route::put('attendances/{attendance}', [AttendanceController::class, 'fix'])->middleware('can:staff.shifts')->name('attendances.fix');
    Route::middleware('can:pos.shift')->group(function () {
        Route::get('shifts', ShiftLogController::class)->name('shifts.index');
        Route::post('shifts', [ShiftController::class, 'store'])->name('shifts.store');
        Route::post('shifts/{shift}/close', [ShiftController::class, 'close'])->name('shifts.close');
    });

    // The bell: each user reads and marks only their own items.
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');

    // Cashiers print with it; the Settings page tests with it.
    Route::middleware(PermissionMiddleware::using('pos.order|settings.printer'))->group(function () {
        Route::get('qz/certificate', [QzController::class, 'certificate'])->name('qz.certificate');
        Route::post('qz/sign', [QzController::class, 'sign'])->name('qz.sign');
    });

    Route::get('kitchen', KitchenController::class)->middleware('can:kitchen.view')->name('kitchen.index');
    Route::post('shared-replacements', [SharedReplacementController::class, 'store'])->middleware(['can:stock.replace_shared', 'throttle:10,1'])->name('shared.replace');
    Route::post('shared-replacements/{replacement}/undo', [SharedReplacementController::class, 'undo'])->middleware('can:stock.replace_shared')->name('shared.undo');
    Route::delete('shared-replacements/{replacement}', [SharedReplacementController::class, 'undo'])->middleware('can:costs.manage')->name('shared.destroy');
    Route::get('pos', [PosController::class, 'index'])->middleware('can:pos.order')->name('pos.index');
    Route::put('favourites/{menuItem}', [FavouriteController::class, 'add'])->middleware('can:pos.order')->name('favourites.add');
    Route::delete('favourites/{menuItem}', [FavouriteController::class, 'remove'])->middleware('can:pos.order')->name('favourites.remove');
    Route::post('bills/{bill}/payments', [PaymentController::class, 'store'])->middleware('can:pos.order')->name('payments.store');
    Route::post('bills/{bill}/shares', [PaymentController::class, 'share'])->middleware('can:pos.order')->name('payments.share');
    Route::middleware('can:pos.order')->group(function () {
        Route::get('payments/{payment}/receipt', ReceiptController::class)->name('payments.receipt');
        Route::post('payments/{payment}/refund', [PaymentController::class, 'refund'])->name('payments.refund');
        Route::get('bills/{bill}/receipts', BillReceiptsController::class)->name('bills.receipts');
    });
    Route::get('orders/export', [OrderHistoryController::class, 'export'])->middleware('can:reports.orders', 'can:reports.export')->name('orders.export');
    Route::get('reports/sales/export', [SalesReportController::class, 'export'])->middleware('can:reports.sales', 'can:reports.export')->name('reports.sales.export');
    Route::get('stock-history/export', [StockHistoryController::class, 'export'])->middleware('can:stock.history', 'can:reports.export')->name('stock.history.export');
    Route::get('orders', OrderHistoryController::class)->middleware('can:reports.orders')->name('orders.index');
    Route::get('reports/sales', SalesReportController::class)->middleware('can:reports.sales')->name('reports.sales');
    Route::get('reports/insights', [InsightController::class, 'index'])->middleware('can:reports.insights')->name('reports.insights');
    Route::post('reports/insights/refresh', [InsightController::class, 'refresh'])->middleware('can:reports.insights', 'can:reports.insights_refresh')->name('reports.insights.refresh');
    Route::middleware('can:costs.manage')->group(function () {
        Route::get('operating-costs', [OperatingCostController::class, 'index'])->name('costs.index');
        Route::post('operating-costs', [OperatingCostController::class, 'store'])->name('costs.store');
        Route::put('operating-costs/{cost}', [OperatingCostController::class, 'update'])->name('costs.update');
        Route::delete('operating-costs/{cost}', [OperatingCostController::class, 'destroy'])->name('costs.destroy');
        Route::post('operating-costs/categories', [OperatingCostController::class, 'storeCategory'])->name('costs.categories.store');
        Route::put('operating-costs/categories/{category}', [OperatingCostController::class, 'updateCategory'])->name('costs.categories.update');
        Route::delete('operating-costs/categories/{category}', [OperatingCostController::class, 'destroyCategory'])->name('costs.categories.destroy');
        Route::get('operating-costs/shared', [SharedReplacementController::class, 'index'])->name('costs.shared');
    });
    // The screen moved from Reports to Master Data.
    Route::redirect('reports/costs', '/operating-costs');
    Route::redirect('reports/costs/shared', '/operating-costs/shared');
    Route::get('reports/attendance/export', [AttendanceReportController::class, 'export'])->middleware('can:staff.attendance', 'can:reports.export')->name('reports.attendance.export');
    Route::get('reports/attendance', [AttendanceReportController::class, 'index'])->middleware('can:staff.attendance')->name('reports.attendance');
    Route::post('reports/attendance/day', [AttendanceReportController::class, 'changeDay'])->middleware('can:staff.shifts')->name('reports.attendance.day');
    Route::controller(OrderController::class)->prefix('orders')->name('orders.')->group(function () {
        Route::post('/', 'store')->middleware('can:pos.order')->name('store');
        Route::post('{order}/accept', 'accept')->middleware('can:pos.accept_qr')->name('accept');
        Route::get('{order}/ticket', 'ticket')->middleware(PermissionMiddleware::using('pos.order|pos.accept_qr'))->name('ticket');
        Route::post('{order}/reject', 'reject')->middleware('can:pos.accept_qr')->name('reject');
        // pos.mark_served or kitchen.update, by target status: checked in the controller.
        Route::post('{order}/status', 'status')->name('status');
        Route::post('{order}/takeaway', 'takeaway')->middleware('can:pos.order')->name('takeaway');
        Route::post('{order}/void', 'void')->middleware('can:pos.void_before_kitchen')->name('void');
        Route::post('{order}/waste-mistake', 'wasteMistake')->middleware('can:pos.order')->name('waste-mistake');
    });

    Route::middleware('can:master.users')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{user}/reset-pin', [UserController::class, 'resetPin'])->name('users.reset-pin');
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });

    Route::get('menu', [MenuItemController::class, 'index'])->name('menu.index'); // items or bundles: the controller checks either permission
    Route::get('promotions', [PromotionController::class, 'index'])->name('promotions.index'); // discounts or banner: the controller checks either permission
    Route::middleware('can:master.menu')->group(function () {
        Route::post('menu', [MenuItemController::class, 'store'])->name('menu.store');
        Route::post('menu-discounts', [MenuDiscountController::class, 'store'])->name('menu-discounts.store');
        Route::put('menu-discounts/{menuDiscount}', [MenuDiscountController::class, 'update'])->name('menu-discounts.update');
        Route::delete('menu-discounts/{menuDiscount}', [MenuDiscountController::class, 'destroy'])->name('menu-discounts.destroy');
        // Multipart forms reach this as POST with _method=put.
        Route::put('menu/{menuItem}', [MenuItemController::class, 'update'])->name('menu.update');
        Route::delete('menu/{menuItem}', [MenuItemController::class, 'destroy'])->name('menu.destroy');
        Route::post('menu/{menuItem}/restore', [MenuItemController::class, 'restore'])->name('menu.restore');
    });

    Route::middleware('can:master.bundles')->group(function () {
        Route::post('bundles', [BundleController::class, 'store'])->name('bundles.store');
        // Multipart forms reach this as POST with _method=put.
        Route::put('bundles/{bundle}', [BundleController::class, 'update'])->name('bundles.update');
        Route::post('bundles/{bundle}/toggle', [BundleController::class, 'toggle'])->name('bundles.toggle');
        Route::delete('bundles/{bundle}', [BundleController::class, 'destroy'])->name('bundles.destroy');
    });

    Route::middleware('can:master.ingredients')->group(function () {
        Route::get('ingredients', [IngredientController::class, 'index'])->name('ingredients.index');
        Route::post('ingredients', [IngredientController::class, 'store'])->name('ingredients.store');
        Route::put('ingredients/{ingredient}', [IngredientController::class, 'update'])->name('ingredients.update');
        Route::delete('ingredients/{ingredient}', [IngredientController::class, 'destroy'])->name('ingredients.destroy');
        Route::post('ingredients/{ingredient}/purchase-units', [IngredientController::class, 'addPurchaseUnit'])->name('ingredients.purchase-units.store');
        Route::post('ingredients/{ingredient}/restore', [IngredientController::class, 'restore'])->name('ingredients.restore');
    });

    Route::middleware('can:master.suppliers')->group(function () {
        Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');
        Route::post('supplier-payables/{goodsReceipt}/paid', [SupplierController::class, 'markPaid'])->name('suppliers.paid');
        Route::delete('supplier-payables/{goodsReceipt}/paid', [SupplierController::class, 'undoPaid'])->name('suppliers.unpaid');
    });

    Route::middleware('can:stock.receive')->group(function () {
        Route::get('goods-receipts', [GoodsReceiptController::class, 'index'])->name('goods-receipts.index');
        Route::post('goods-receipts', [GoodsReceiptController::class, 'store'])->name('goods-receipts.store');
        Route::get('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'show'])->name('goods-receipts.show');
        Route::put('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'update'])->name('goods-receipts.update');
        Route::post('goods-receipts/{goodsReceipt}/post', [GoodsReceiptController::class, 'post'])->name('goods-receipts.post');
        Route::post('goods-receipts/{goodsReceipt}/photo', [GoodsReceiptController::class, 'photo'])->name('goods-receipts.photo');
    });

    Route::middleware('can:master.customers')->group(function () {
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::put('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::post('customers/{customer}/remove-data', [CustomerController::class, 'removeData'])->name('customers.remove-data');
    });

    Route::middleware('can:master.tables')->group(function () {
        Route::get('tables', [TableController::class, 'index'])->name('tables.index');
        Route::get('tables/print', [TableController::class, 'print'])->name('tables.print');
        Route::post('tables', [TableController::class, 'store'])->name('tables.store');
        Route::put('tables/{table}', [TableController::class, 'update'])->name('tables.update');
        Route::delete('tables/{table}', [TableController::class, 'destroy'])->name('tables.destroy');
        Route::post('tables/{table}/regenerate', [TableController::class, 'regenerate'])->name('tables.regenerate');
    });

    Route::middleware('can:master.parameters')->group(function () {
        Route::get('parameters', [ParameterController::class, 'index'])->name('parameters.index');
        Route::post('parameters/{group}', [ParameterController::class, 'store'])->name('parameters.store');
        Route::put('parameters/{group}/{id}', [ParameterController::class, 'update'])->name('parameters.update');
        Route::delete('parameters/{group}/{id}', [ParameterController::class, 'destroy'])->name('parameters.destroy');
    });

    Route::controller(OpnameController::class)->prefix('stock-opname')->name('stock-opname.')->group(function () {
        // Either permission opens the list and a count; the actions are split: counters count, the approver posts.
        Route::get('/', 'index')->name('index');
        Route::get('{opname}', 'show')->name('show');
        Route::middleware('can:stock.opname')->group(function () {
            Route::post('/', 'store')->name('store');
            Route::put('{opname}', 'update')->name('update');
            Route::post('{opname}/submit', 'submit')->name('submit');
        });
        Route::middleware('can:stock.opname_approve')->group(function () {
            Route::post('{opname}/approve', 'approve')->name('approve');
            Route::post('{opname}/reject', 'reject')->name('reject');
        });
        Route::post('{opname}/cancel', 'cancel')->name('cancel'); // permission by status, in the controller
    });

    Route::post('stock-waste', [WasteController::class, 'store'])->middleware(['can:stock.waste', 'throttle:30,1'])->name('stock.waste');
    Route::post('stock-waste/dish', [WasteController::class, 'storeDish'])->middleware(['can:stock.waste', 'throttle:30,1'])->name('stock.waste.dish');
    Route::get('stock-history', StockHistoryController::class)->middleware('can:stock.history')->name('stock.history');

    // Per-field-group permission checks live in the controller (settings.outlet / settings.printer).
    Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
    Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
    Route::put('settings/notifications', [NotificationSettingController::class, 'update'])->middleware('can:settings.notifications')->name('settings.notifications');
    Route::put('settings/insights', [SettingController::class, 'insights'])->middleware('can:settings.outlet')->name('settings.insights');
    Route::post('settings/appearance', [SettingController::class, 'appearance'])->name('settings.appearance');
    Route::post('settings/queue-token', [SettingController::class, 'regenerateToken'])->middleware('can:settings.outlet')->name('settings.queue-token');

    Route::middleware('can:settings.banner')->prefix('settings/banner')->name('banner.')->group(function () {
        Route::post('slides', [BannerController::class, 'store'])->name('store');
        Route::put('slides/order', [BannerController::class, 'reorder'])->name('reorder');
        Route::put('slides/{slide}', [BannerController::class, 'update'])->name('update'); // multipart arrives as POST with _method=put
        Route::delete('slides/{slide}', [BannerController::class, 'destroy'])->name('destroy');
        Route::put('options', [BannerController::class, 'options'])->name('options');
    });

    Route::middleware('can:settings.access')->group(function () {
        Route::get('access', [AccessController::class, 'index'])->name('access.index');
        Route::put('access', [AccessController::class, 'update'])->name('access.update');
        Route::post('access/roles', [AccessController::class, 'storeRole'])->name('access.roles.store');
        Route::delete('access/roles/{role}', [AccessController::class, 'destroyRole'])->name('access.roles.destroy');
    });
});
