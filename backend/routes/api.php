<?php

use App\Http\Controllers\Api\V1\AlertController;
use App\Http\Controllers\Api\V1\ArticleController;
use App\Http\Controllers\Api\V1\ArticleImageController;
use App\Http\Controllers\Api\V1\ArticleStockController;
use App\Http\Controllers\Api\V1\Auth\ChangePasswordController;
use App\Http\Controllers\Api\V1\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\ResendVerificationEmailController;
use App\Http\Controllers\Api\V1\Auth\ResetPasswordController;
use App\Http\Controllers\Api\V1\Auth\VerifyEmailController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CompanyProfileController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\Meta\CountriesController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\SaleMetaController;
use App\Http\Controllers\Api\V1\SalePaymentController;
use App\Http\Controllers\Api\V1\StockAvailabilityController;
use App\Http\Controllers\Api\V1\StockEntryController;
use App\Http\Controllers\Api\V1\StockEntryDocumentController;
use App\Http\Controllers\Api\V1\StockExitController;
use App\Http\Controllers\Api\V1\StockInventoryController;
use App\Http\Controllers\Api\V1\StockMetaController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\TeamInvitationController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\WarehouseController;
use App\Http\Controllers\Api\V1\TeamAccountController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('meta/countries', CountriesController::class)
        ->middleware('throttle:60,1')
        ->name('meta.countries');

    Route::get('files/articles/{article}/image', [ArticleImageController::class, 'show'])
        ->middleware(['signed', 'throttle:240,1'])
        ->name('articles.image');

    Route::get('files/tenants/{tenant}/logo', [CompanyProfileController::class, 'logo'])
        ->middleware(['signed', 'throttle:240,1'])
        ->name('tenants.logo');

    Route::get('meta/stock', StockMetaController::class)
        ->middleware('throttle:60,1')
        ->name('meta.stock');

    Route::get('meta/sales', SaleMetaController::class)
        ->middleware('throttle:60,1')
        ->name('meta.sales');

    Route::get('files/stock-entries/{entry}/document', [StockEntryDocumentController::class, 'show'])
        ->middleware(['signed', 'throttle:240,1'])
        ->name('stock-entries.document');

    Route::get('invitations/{token}', [InvitationController::class, 'show'])
        ->middleware('throttle:30,1')
        ->name('invitations.show');

    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])
        ->middleware('throttle:10,1')
        ->name('invitations.accept');

    Route::prefix('auth')->group(function (): void {
        Route::post('register', RegisterController::class)
            ->middleware('throttle:register')
            ->name('auth.register');

        Route::post('email/resend', ResendVerificationEmailController::class)
            ->middleware('throttle:resend-verification')
            ->name('auth.email.resend');

        Route::get('email/verify/{id}/{hash}', VerifyEmailController::class)
            ->middleware('throttle:verify-email')
            ->name('verification.verify');

        Route::post('login', LoginController::class)
            ->middleware('throttle:login')
            ->name('auth.login');

        Route::post('forgot-password', ForgotPasswordController::class)
            ->middleware('throttle:forgot-password')
            ->name('auth.password.forgot');

        Route::post('reset-password', ResetPasswordController::class)
            ->middleware('throttle:reset-password')
            ->name('auth.password.reset');

        Route::post('password/change', ChangePasswordController::class)
            ->middleware(['auth:sanctum', 'throttle:10,1'])
            ->name('auth.password.change');

        Route::post('logout', LogoutController::class)
            ->middleware('auth:sanctum')
            ->name('auth.logout');
    });

    Route::get('me', MeController::class)
        ->middleware('auth:sanctum')
        ->name('me');

        Route::middleware(['auth:sanctum', 'password.changed', 'tenant', 'tenant.writable'])->group(function (): void {
        Route::apiResource('warehouses', WarehouseController::class);
        Route::post('warehouses/{warehouse}/set-main', [WarehouseController::class, 'setMain'])->name('warehouses.set-main');
        Route::post('warehouses/{warehouse}/activate', [WarehouseController::class, 'activate'])->name('warehouses.activate');
        Route::post('warehouses/{warehouse}/deactivate', [WarehouseController::class, 'deactivate'])->name('warehouses.deactivate');

        Route::apiResource('categories', CategoryController::class);
        Route::post('categories/{category}/activate', [CategoryController::class, 'activate'])->name('categories.activate');
        Route::post('categories/{category}/deactivate', [CategoryController::class, 'deactivate'])->name('categories.deactivate');

        Route::apiResource('suppliers', SupplierController::class);
        Route::post('suppliers/{supplier}/activate', [SupplierController::class, 'activate'])->name('suppliers.activate');
        Route::post('suppliers/{supplier}/deactivate', [SupplierController::class, 'deactivate'])->name('suppliers.deactivate');

        Route::apiResource('units', UnitController::class);
        Route::post('units/{unit}/activate', [UnitController::class, 'activate'])->name('units.activate');
        Route::post('units/{unit}/deactivate', [UnitController::class, 'deactivate'])->name('units.deactivate');

        Route::apiResource('articles', ArticleController::class);
        Route::post('articles/{article}/activate', [ArticleController::class, 'activate'])->name('articles.activate');
        Route::post('articles/{article}/deactivate', [ArticleController::class, 'deactivate'])->name('articles.deactivate');
        Route::get('articles/{article}/price-history', [ArticleController::class, 'priceHistory'])->name('articles.price-history');
        Route::post('articles/{article}/image', [ArticleImageController::class, 'store'])->name('articles.image.store');
        Route::delete('articles/{article}/image', [ArticleImageController::class, 'destroy'])->name('articles.image.destroy');

        Route::get('articles/{article}/stock', [ArticleStockController::class, 'show'])->name('articles.stock');

        Route::apiResource('stock-entries', StockEntryController::class)->parameters(['stock-entries' => 'stock_entry']);
        Route::post('stock-entries/{stock_entry}/validate', [StockEntryController::class, 'validateEntry'])->name('stock-entries.validate');
        Route::post('stock-entries/{stock_entry}/cancel', [StockEntryController::class, 'cancel'])->name('stock-entries.cancel');
        Route::post('stock-entries/{stock_entry}/document', [StockEntryDocumentController::class, 'store'])->name('stock-entries.document.store');
        Route::delete('stock-entries/{stock_entry}/document', [StockEntryDocumentController::class, 'destroy'])->name('stock-entries.document.destroy');

        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('alerts/summary', [AlertController::class, 'summary'])->name('alerts.summary');
        Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');

        Route::apiResource('stock-exits', StockExitController::class)
            ->parameters(['stock-exits' => 'stock_exit'])
            ->names('stock-exits');
        Route::post('stock-exits/{stock_exit}/validate', [StockExitController::class, 'validateExit'])->name('stock-exits.validate');
        Route::post('stock-exits/{stock_exit}/cancel', [StockExitController::class, 'cancel'])->name('stock-exits.cancel');

        Route::apiResource('customers', CustomerController::class);
        Route::post('customers/{customer}/activate', [CustomerController::class, 'activate'])->name('customers.activate');
        Route::post('customers/{customer}/deactivate', [CustomerController::class, 'deactivate'])->name('customers.deactivate');

        Route::apiResource('sales', SaleController::class)->only(['index', 'show', 'store']);
        Route::post('sales/{sale}/cancel', [SaleController::class, 'cancel'])->name('sales.cancel');
        Route::post('sales/{sale}/payments', [SalePaymentController::class, 'store'])->name('sales.payments.store');
        Route::post('sales/{sale}/payments/{payment}/void', [SalePaymentController::class, 'void'])->name('sales.payments.void');
        Route::post('customers/{customer}/payments', [SalePaymentController::class, 'storeForCustomer'])->name('customers.payments.store');

        Route::get('company-profile', [CompanyProfileController::class, 'show'])->name('company-profile.show');
        Route::put('company-profile', [CompanyProfileController::class, 'update'])->name('company-profile.update');
        Route::post('company-profile/logo', [CompanyProfileController::class, 'storeLogo'])->name('company-profile.logo.store');
        Route::delete('company-profile/logo', [CompanyProfileController::class, 'destroyLogo'])->name('company-profile.logo.destroy');

        Route::get('stock/articles', StockAvailabilityController::class)->name('stock.articles');

        Route::apiResource('stock-transfers', StockTransferController::class)
            ->parameters(['stock-transfers' => 'stock_transfer'])
            ->names('stock-transfers');
        Route::post('stock-transfers/{stock_transfer}/validate', [StockTransferController::class, 'validateTransfer'])->name('stock-transfers.validate');
        Route::post('stock-transfers/{stock_transfer}/cancel', [StockTransferController::class, 'cancel'])->name('stock-transfers.cancel');

        Route::apiResource('stock-inventories', StockInventoryController::class)
            ->only(['index', 'show', 'store', 'destroy'])
            ->parameters(['stock-inventories' => 'stock_inventory'])
            ->names('stock-inventories');
        Route::put('stock-inventories/{stock_inventory}/lines', [StockInventoryController::class, 'saveCounts'])->name('stock-inventories.lines.save');
        Route::post('stock-inventories/{stock_inventory}/lines', [StockInventoryController::class, 'addLine'])->name('stock-inventories.lines.add');
        Route::delete('stock-inventories/{stock_inventory}/lines/{line}', [StockInventoryController::class, 'removeLine'])->name('stock-inventories.lines.remove');
        Route::post('stock-inventories/{stock_inventory}/finish', [StockInventoryController::class, 'finish'])->name('stock-inventories.finish');
        Route::post('stock-inventories/{stock_inventory}/reopen', [StockInventoryController::class, 'reopen'])->name('stock-inventories.reopen');
        Route::post('stock-inventories/{stock_inventory}/validate', [StockInventoryController::class, 'validateInventory'])->name('stock-inventories.validate');

        Route::get('team', [TeamController::class, 'index'])->name('team.index');
        Route::get('team/events', [TeamController::class, 'events'])->name('team.events');
        Route::patch('team/members/{member}', [TeamController::class, 'updateRole'])->name('team.members.role');
        Route::post('team/members/{member}/suspend', [TeamController::class, 'suspend'])->name('team.members.suspend');
        Route::post('team/members/{member}/reactivate', [TeamController::class, 'reactivate'])->name('team.members.reactivate');
        Route::delete('team/members/{member}', [TeamController::class, 'destroy'])->name('team.members.destroy');
        Route::get('team/invitations', [TeamInvitationController::class, 'index'])->name('team.invitations.index');
        Route::post('team/invitations', [TeamInvitationController::class, 'store'])->name('team.invitations.store');
        Route::post('team/invitations/{invitation}/resend', [TeamInvitationController::class, 'resend'])->name('team.invitations.resend');
        Route::delete('team/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('team.invitations.destroy');
                Route::post('team/members', [TeamAccountController::class, 'store'])->name('team.members.store');
        Route::post('team/members/{member}/reset-password', [TeamAccountController::class, 'resetPassword'])->name('team.members.reset-password');
    });
});
