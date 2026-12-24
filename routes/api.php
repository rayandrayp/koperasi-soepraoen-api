<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CashShiftController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HeldCartController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\IntegrationClientController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\LoanRuleController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MemberOrderController;
use App\Http\Controllers\MemberSavingsLoanController;
use App\Http\Controllers\MemberStoreCreditController;
use App\Http\Controllers\MemberWalletController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PayTokenController;
use App\Http\Controllers\PosBillController;
use App\Http\Controllers\ProductBarcodeController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductPhotoController;
use App\Http\Controllers\ProductStockController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\QrisPaymentController;
use App\Http\Controllers\RankController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SalaryTopupController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SatkerController;
use App\Http\Controllers\SavingsController;
use App\Http\Controllers\SavingsLoanPostingController;
use App\Http\Controllers\StocktakeController;
use App\Http\Controllers\StoreCreditController;
use App\Http\Controllers\StoreCreditReportController;
use App\Http\Controllers\StoreReportController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UsipaExportController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\WorkUnitController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('auth.login');

// Notifikasi payment gateway: tanpa sesi/CSRF, keaslian diperiksa lewat signature.
Route::post('/webhooks/midtrans', [PaymentWebhookController::class, 'midtrans'])
    ->middleware('throttle:webhooks')
    ->name('webhooks.midtrans');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
        ->middleware('throttle:login')
        ->name('auth.change-password');
    Route::get('/me', [AuthController::class, 'me'])->name('me');

    Route::middleware('password.changed')->group(function () {
        Route::apiResource('work-units', WorkUnitController::class)->only(['index', 'store', 'update']);
        Route::apiResource('categories', CategoryController::class)->only(['index', 'store', 'update']);
        Route::apiResource('units', UnitController::class)->only(['index', 'store', 'update']);
        Route::apiResource('ranks', RankController::class)->only(['index', 'store', 'update']);
        Route::apiResource('satkers', SatkerController::class)->only(['index', 'store', 'update']);

        Route::apiResource('members', MemberController::class)->only(['index', 'store', 'show', 'update']);
        Route::post('/members/issue-passwords', [MemberController::class, 'issuePasswords'])->name('members.issue-passwords');
        Route::post('/members/{member}/activate', [MemberController::class, 'activate'])->name('members.activate');
        Route::post('/members/{member}/deactivate', [MemberController::class, 'deactivate'])->name('members.deactivate');
        Route::post('/members/{member}/membership-status', [MemberController::class, 'changeMembershipStatus'])->name('members.membership-status');
        Route::post('/members/{member}/reset-password', [MemberController::class, 'resetPassword'])->name('members.reset-password');

        Route::get('/products/lookup', [ProductController::class, 'lookup'])->name('products.lookup');
        Route::apiResource('products', ProductController::class)->only(['index', 'store', 'show', 'update']);
        Route::post('/products/{product}/barcodes', [ProductBarcodeController::class, 'store'])->name('products.barcodes.store');
        Route::delete('/products/{product}/barcodes/{barcode}', [ProductBarcodeController::class, 'destroy'])->name('products.barcodes.destroy');
        Route::post('/products/{product}/photo', [ProductPhotoController::class, 'store'])->name('products.photo.store');
        Route::delete('/products/{product}/photo', [ProductPhotoController::class, 'destroy'])->name('products.photo.destroy');

        Route::get('/products/{product}/stock-movements', [ProductStockController::class, 'movements'])->middleware('throttle:documents')->name('products.stock-movements');
        Route::post('/products/{product}/stock-adjustments', [ProductStockController::class, 'adjust'])->name('products.stock-adjustments');

        Route::apiResource('suppliers', SupplierController::class)->only(['index', 'store', 'update']);

        Route::get('/purchases', [PurchaseController::class, 'index'])->middleware('throttle:documents')->name('purchases.index');
        Route::apiResource('purchases', PurchaseController::class)->only(['store', 'show']);
        Route::post('/purchases/{purchase}/void', [PurchaseController::class, 'void'])->name('purchases.void');

        Route::apiResource('stocktakes', StocktakeController::class)->only(['index', 'store', 'show']);
        Route::get('/stocktakes/{stocktake}/items', [StocktakeController::class, 'items'])->name('stocktakes.items');
        Route::get('/stocktakes/{stocktake}/worksheet', [StocktakeController::class, 'worksheet'])->middleware('throttle:documents')->name('stocktakes.worksheet');
        Route::put('/stocktakes/{stocktake}/items', [StocktakeController::class, 'count'])->name('stocktakes.count');
        Route::post('/stocktakes/{stocktake}/confirm', [StocktakeController::class, 'confirm'])->name('stocktakes.confirm');
        Route::post('/stocktakes/{stocktake}/cancel', [StocktakeController::class, 'cancel'])->name('stocktakes.cancel');

        Route::get('/shifts/current', [CashShiftController::class, 'current'])->name('shifts.current');
        Route::get('/shifts', [CashShiftController::class, 'index'])->middleware('throttle:documents')->name('shifts.index');
        Route::post('/shifts', [CashShiftController::class, 'store'])->name('shifts.store');
        Route::get('/shifts/{shift}', [CashShiftController::class, 'show'])->name('shifts.show');
        Route::post('/shifts/{shift}/close', [CashShiftController::class, 'close'])->name('shifts.close');

        Route::apiResource('held-carts', HeldCartController::class)->only(['index', 'store', 'update', 'destroy']);

        Route::post('/sales/preview', [SaleController::class, 'preview'])->name('sales.preview');
        Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
        Route::post('/sales', [SaleController::class, 'store'])->middleware('throttle:sales')->name('sales.store');
        Route::get('/sales/{sale}', [SaleController::class, 'show'])->name('sales.show');
        Route::get('/sales/{sale}/receipt', [SaleController::class, 'receipt'])->name('sales.receipt');
        Route::post('/sales/{sale}/void', [SaleController::class, 'void'])->middleware('throttle:sales')->name('sales.void');
        Route::post('/sales/{sale}/return', [SaleController::class, 'return'])->middleware('throttle:sales')->name('sales.return');

        // Saldo anggota (aplikasi anggota).
        Route::get('/me/wallet', [MemberWalletController::class, 'show'])->name('me.wallet');
        Route::get('/me/wallet/transactions', [MemberWalletController::class, 'transactions'])->middleware('throttle:documents')->name('me.wallet.transactions');
        Route::put('/me/wallet/pin', [MemberWalletController::class, 'changePin'])->middleware('throttle:pin')->name('me.wallet.pin');
        Route::post('/me/pay-tokens', [MemberWalletController::class, 'issueToken'])->middleware('throttle:pin')->name('me.pay-tokens.store');
        Route::get('/me/pay-tokens/{payToken}', [MemberWalletController::class, 'showToken'])->name('me.pay-tokens.show');
        Route::get('/me/pos-bills/{code}', [MemberWalletController::class, 'showBill'])->name('me.pos-bills.show');
        Route::post('/me/pos-bills/{code}/authorize', [MemberWalletController::class, 'authorizeBill'])->middleware('throttle:pin')->name('me.pos-bills.authorize');

        // Belanja online (aplikasi anggota).
        Route::get('/catalog/products', [CatalogController::class, 'products'])->name('catalog.products');
        Route::get('/catalog/products/{product}', [CatalogController::class, 'product'])->whereNumber('product')->name('catalog.products.show');
        Route::get('/catalog/categories', [CatalogController::class, 'categories'])->name('catalog.categories');
        Route::get('/store', [CatalogController::class, 'store'])->name('store');
        Route::post('/me/orders/preview', [MemberOrderController::class, 'preview'])->name('me.orders.preview');
        Route::get('/me/orders', [MemberOrderController::class, 'index'])->name('me.orders.index');
        Route::post('/me/orders', [MemberOrderController::class, 'store'])->middleware('throttle:orders')->name('me.orders.store');
        Route::get('/me/orders/{order}', [MemberOrderController::class, 'show'])->name('me.orders.show');
        Route::post('/me/orders/{order}/cancel', [MemberOrderController::class, 'cancel'])->name('me.orders.cancel');

        // Pesanan online (staf).
        Route::get('/orders', [OrderController::class, 'index'])->middleware('throttle:documents')->name('orders.index');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/status', [OrderController::class, 'status'])->name('orders.status');
        Route::post('/orders/{order}/complete', [OrderController::class, 'complete'])->middleware('throttle:sales')->name('orders.complete');
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');

        // Pembayaran saldo di kasir.
        Route::post('/pay-tokens/claim', [PayTokenController::class, 'claim'])->middleware('throttle:wallet-pos')->name('pay-tokens.claim');
        Route::post('/pay-tokens/{payToken}/cancel', [PayTokenController::class, 'cancel'])->name('pay-tokens.cancel');
        Route::post('/pos-bills', [PosBillController::class, 'store'])->middleware('throttle:wallet-pos')->name('pos-bills.store');
        Route::get('/pos-bills/{posBill}', [PosBillController::class, 'show'])->name('pos-bills.show');
        Route::post('/pos-bills/{posBill}/cancel', [PosBillController::class, 'cancel'])->name('pos-bills.cancel');

        // QRIS di kasir (payment gateway).
        Route::post('/qris-payments', [QrisPaymentController::class, 'store'])->middleware('throttle:qris')->name('qris-payments.store');
        Route::get('/qris-payments/{payment}', [QrisPaymentController::class, 'show'])->name('qris-payments.show');
        Route::post('/qris-payments/{payment}/cancel', [QrisPaymentController::class, 'cancel'])->middleware('throttle:qris')->name('qris-payments.cancel');

        // Saldo anggota (admin).
        Route::get('/wallets/reconciliation', [WalletController::class, 'reconciliation'])->name('wallets.reconciliation');
        Route::get('/members/{member}/wallet', [WalletController::class, 'show'])->name('members.wallet');
        Route::get('/members/{member}/wallet/transactions', [WalletController::class, 'transactions'])->middleware('throttle:documents')->name('members.wallet.transactions');
        Route::post('/members/{member}/wallet/adjustments', [WalletController::class, 'adjust'])->name('members.wallet.adjustments');
        Route::post('/members/{member}/wallet/reset-pin', [WalletController::class, 'resetPin'])->name('members.wallet.reset-pin');

        // Laporan dan dashboard (admin).
        Route::middleware('throttle:reports')->prefix('reports')->name('reports.')->group(function () {
            Route::get('/dashboard', [ReportController::class, 'dashboard'])->name('dashboard');
            Route::get('/sales', [ReportController::class, 'sales'])->middleware('throttle:documents')->name('sales');
            Route::get('/sales/products', [ReportController::class, 'products'])->middleware('throttle:documents')->name('sales.products');
            Route::get('/sales/transactions', [ReportController::class, 'transactions'])->middleware('throttle:documents')->name('sales.transactions');
            Route::get('/stock', [ReportController::class, 'stock'])->middleware('throttle:documents')->name('stock');
            Route::get('/wallets', [ReportController::class, 'wallets'])->middleware('throttle:documents')->name('wallets');
            Route::get('/member-purchases', [StoreReportController::class, 'memberPurchases'])->middleware('throttle:documents')->name('member-purchases');
            Route::get('/monthly', [StoreReportController::class, 'monthly'])->middleware('throttle:documents')->name('monthly');
            Route::get('/stocktakes', [StoreReportController::class, 'stocktakes'])->middleware('throttle:documents')->name('stocktakes');
            Route::get('/store-credit-limits', [StoreCreditReportController::class, 'limits'])->middleware('throttle:documents')->name('store-credit-limits');
            Route::get('/store-credit-overdue', [StoreCreditReportController::class, 'overdue'])->middleware('throttle:documents')->name('store-credit-overdue');
            Route::get('/store-credit-customers', [StoreCreditReportController::class, 'customers'])->middleware('throttle:documents')->name('store-credit-customers');
        });

        // Top-up saldo potong gaji (admin).
        Route::get('/salary-topups/periods', [SalaryTopupController::class, 'periods'])->name('salary-topups.periods');
        Route::get('/salary-topups', [SalaryTopupController::class, 'index'])->middleware('throttle:documents')->name('salary-topups.index');
        Route::post('/salary-topups', [SalaryTopupController::class, 'store'])->name('salary-topups.store');
        Route::get('/salary-topups/{salaryTopup}', [SalaryTopupController::class, 'show'])->name('salary-topups.show');
        Route::get('/salary-topups/{salaryTopup}/items', [SalaryTopupController::class, 'items'])->name('salary-topups.items');
        Route::get('/salary-topups/{salaryTopup}/invalid-items.csv', [SalaryTopupController::class, 'invalidItems'])->name('salary-topups.invalid-items');
        Route::post('/salary-topups/{salaryTopup}/confirm', [SalaryTopupController::class, 'confirm'])->name('salary-topups.confirm');
        Route::post('/salary-topups/{salaryTopup}/cancel', [SalaryTopupController::class, 'cancel'])->name('salary-topups.cancel');

        // Simpan pinjam: aturan dan simulasi (anggota dan staf).
        Route::get('/loan-rules', [LoanRuleController::class, 'rules'])->name('loan-rules');
        Route::get('/loan-simulation', [LoanRuleController::class, 'simulate'])->name('loan-simulation');

        // Simpan pinjam (aplikasi anggota).
        Route::get('/me/savings', [MemberSavingsLoanController::class, 'savings'])->name('me.savings');
        Route::get('/me/savings/transactions', [MemberSavingsLoanController::class, 'savingsTransactions'])->name('me.savings.transactions');
        Route::get('/me/loans', [MemberSavingsLoanController::class, 'loans'])->name('me.loans.index');
        Route::post('/me/loans', [MemberSavingsLoanController::class, 'apply'])->middleware('throttle:loans')->name('me.loans.store');
        Route::get('/me/loans/{loan}', [MemberSavingsLoanController::class, 'loan'])->name('me.loans.show');

        // Simpan pinjam (admin).
        Route::get('/savings-loans/summary', [SavingsController::class, 'summary'])->middleware('throttle:documents')->name('savings-loans.summary');
        Route::get('/savings', [SavingsController::class, 'index'])->middleware('throttle:documents')->name('savings.index');
        Route::get('/members/{member}/savings', [SavingsController::class, 'show'])->name('members.savings');
        Route::get('/members/{member}/savings/transactions', [SavingsController::class, 'transactions'])->middleware('throttle:documents')->name('members.savings.transactions');
        Route::post('/members/{member}/savings/sukarela', [SavingsController::class, 'deposit'])->name('members.savings.sukarela');
        Route::post('/savings-transactions/{savingsTransaction}/reverse', [SavingsController::class, 'reverse'])->name('savings-transactions.reverse');
        Route::get('/loans', [LoanController::class, 'index'])->middleware('throttle:documents')->name('loans.index');
        Route::get('/loans/{loan}', [LoanController::class, 'show'])->name('loans.show');
        Route::post('/loans/{loan}/approve', [LoanController::class, 'approve'])->name('loans.approve');
        Route::post('/loans/{loan}/reject', [LoanController::class, 'reject'])->name('loans.reject');
        Route::post('/loans/{loan}/installments/pay', [LoanController::class, 'payInstallment'])->name('loans.installments.pay');
        Route::get('/loans/{loan}/payoff-quote', [LoanController::class, 'payoffQuote'])->name('loans.payoff-quote');
        Route::post('/loans/{loan}/payoff', [LoanController::class, 'payoff'])->name('loans.payoff');

        // Kredit belanja potong gaji.
        Route::get('/me/store-credit', [MemberStoreCreditController::class, 'summary'])->name('me.store-credit');
        Route::get('/me/store-credits', [MemberStoreCreditController::class, 'index'])->name('me.store-credits.index');
        Route::get('/me/store-credits/{storeCredit}', [MemberStoreCreditController::class, 'show'])->name('me.store-credits.show');
        Route::get('/store-credits', [StoreCreditController::class, 'index'])->middleware('throttle:documents')->name('store-credits.index');
        Route::get('/store-credits/{storeCredit}', [StoreCreditController::class, 'show'])->name('store-credits.show');
        Route::post('/store-credits/{storeCredit}/installments/pay', [StoreCreditController::class, 'payInstallment'])->name('store-credits.installments.pay');
        Route::get('/store-credits/{storeCredit}/card', [StoreCreditController::class, 'card'])->middleware('throttle:documents')->name('store-credits.card');
        Route::get('/store-credit-payments/{storeCreditPayment}/receipt', [StoreCreditController::class, 'receipt'])->name('store-credit-payments.receipt');
        Route::get('/members/{member}/store-credit', [StoreCreditController::class, 'member'])->name('members.store-credit');

        // Potong gaji simpan pinjam (admin).
        Route::get('/savings-loan-postings/next', [SavingsLoanPostingController::class, 'next'])->name('savings-loan-postings.next');
        Route::get('/savings-loan-postings', [SavingsLoanPostingController::class, 'index'])->name('savings-loan-postings.index');
        Route::post('/savings-loan-postings', [SavingsLoanPostingController::class, 'store'])->name('savings-loan-postings.store');
        Route::get('/savings-loan-postings/{savingsLoanPosting}', [SavingsLoanPostingController::class, 'show'])->name('savings-loan-postings.show');
        Route::get('/savings-loan-postings/{savingsLoanPosting}/items', [SavingsLoanPostingController::class, 'items'])->name('savings-loan-postings.items');
        Route::get('/savings-loan-postings/{savingsLoanPosting}/issues', [SavingsLoanPostingController::class, 'issues'])->name('savings-loan-postings.issues');
        Route::get('/savings-loan-postings/{savingsLoanPosting}/deduction-list.csv', [SavingsLoanPostingController::class, 'deductionList'])->name('savings-loan-postings.deduction-list');
        Route::get('/savings-loan-postings/{savingsLoanPosting}/follow-up.csv', [SavingsLoanPostingController::class, 'followUp'])->name('savings-loan-postings.follow-up');
        Route::get('/savings-loan-postings/{savingsLoanPosting}/deduction-list', [SavingsLoanPostingController::class, 'deductionListDocument'])->middleware('throttle:documents')->name('savings-loan-postings.deduction-list.document');
        Route::get('/savings-loan-postings/{savingsLoanPosting}/follow-up', [SavingsLoanPostingController::class, 'followUpDocument'])->middleware('throttle:documents')->name('savings-loan-postings.follow-up.document');
        Route::post('/savings-loan-postings/{savingsLoanPosting}/realization', [SavingsLoanPostingController::class, 'realization'])->name('savings-loan-postings.realization');
        Route::post('/savings-loan-postings/{savingsLoanPosting}/post', [SavingsLoanPostingController::class, 'post'])->name('savings-loan-postings.post');
        Route::post('/savings-loan-postings/{savingsLoanPosting}/cancel', [SavingsLoanPostingController::class, 'cancel'])->name('savings-loan-postings.cancel');

        // Berkas impor USIPA (admin).
        Route::middleware('throttle:documents')->prefix('exports/usipa')->name('exports.usipa.')->group(function () {
            Route::get('/members', [UsipaExportController::class, 'members'])->name('members');
            Route::get('/savings', [UsipaExportController::class, 'savings'])->name('savings');
            Route::get('/loans', [UsipaExportController::class, 'loans'])->name('loans');
        });

        // Klien integrasi API bridging PUSKOPAD (admin).
        Route::get('/integration-clients', [IntegrationClientController::class, 'index'])->name('integration-clients.index');
        Route::post('/integration-clients', [IntegrationClientController::class, 'store'])->name('integration-clients.store');
        Route::get('/integration-clients/{integrationClient}', [IntegrationClientController::class, 'show'])->name('integration-clients.show');
        Route::patch('/integration-clients/{integrationClient}', [IntegrationClientController::class, 'update'])->name('integration-clients.update');
        Route::post('/integration-clients/{integrationClient}/tokens', [IntegrationClientController::class, 'issueToken'])->name('integration-clients.tokens.store');
        Route::delete('/integration-clients/{integrationClient}/tokens/{token}', [IntegrationClientController::class, 'revokeToken'])->whereNumber('token')->name('integration-clients.tokens.destroy');
        Route::get('/integration-access-logs', [IntegrationClientController::class, 'accessLogs'])->middleware(['throttle:reports', 'throttle:documents'])->name('integration-access-logs.index');

        // Akun staf dan audit log (admin).
        Route::apiResource('users', UserController::class)->only(['index', 'store', 'show', 'update']);
        Route::post('/users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
        Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
        Route::middleware('throttle:reports')->group(function () {
            Route::get('/audit-logs/actions', [AuditLogController::class, 'actions'])->name('audit-logs.actions');
            Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('throttle:documents')->name('audit-logs.index');
        });

        Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
        Route::post('/imports/products', [ImportController::class, 'storeProducts'])->name('imports.products.store');
        Route::post('/imports/members', [ImportController::class, 'storeMembers'])->name('imports.members.store');
        Route::post('/imports/opening-balances', [ImportController::class, 'storeOpeningBalances'])->name('imports.opening-balances.store');
        Route::post('/imports/opening-savings', [ImportController::class, 'storeOpeningSavings'])->name('imports.opening-savings.store');
        Route::post('/imports/opening-loans', [ImportController::class, 'storeOpeningLoans'])->name('imports.opening-loans.store');
        Route::post('/imports/opening-store-credits', [ImportController::class, 'storeOpeningStoreCredits'])->name('imports.opening-store-credits.store');
        Route::get('/imports/{import}', [ImportController::class, 'show'])->name('imports.show');
        Route::get('/imports/{import}/rows', [ImportController::class, 'rows'])->name('imports.rows');
        Route::get('/imports/{import}/invalid-rows.csv', [ImportController::class, 'invalidRows'])->name('imports.invalid-rows');
        Route::post('/imports/{import}/commit', [ImportController::class, 'commit'])->name('imports.commit');
        Route::post('/imports/{import}/cancel', [ImportController::class, 'cancel'])->name('imports.cancel');
    });
});
