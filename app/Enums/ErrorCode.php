<?php

namespace App\Enums;

/**
 * Kode error yang stabil untuk dipakai frontend. Nilai yang sudah terbit
 * tidak boleh diganti; tambahkan kode baru dan catat di docs/CHANGELOG-API.md.
 */
enum ErrorCode: string
{
    // Umum (HTTP)
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case CsrfTokenMismatch = 'CSRF_TOKEN_MISMATCH';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';
    case HttpError = 'HTTP_ERROR';
    case ServerError = 'SERVER_ERROR';

    // Autentikasi
    case InvalidCredentials = 'INVALID_CREDENTIALS';
    case AccountInactive = 'ACCOUNT_INACTIVE';
    case PasswordChangeRequired = 'PASSWORD_CHANGE_REQUIRED';
    case TemporaryPasswordExpired = 'TEMPORARY_PASSWORD_EXPIRED';

    // Impor
    case ImportStale = 'IMPORT_STALE';
    case ImportCancelled = 'IMPORT_CANCELLED';
    case ImportEmpty = 'IMPORT_EMPTY';

    // Stok
    case PurchaseAlreadyVoided = 'PURCHASE_ALREADY_VOIDED';
    case StocktakeClosed = 'STOCKTAKE_CLOSED';
    case StocktakeEmpty = 'STOCKTAKE_EMPTY';

    // Kasir
    case IdempotencyKeyReused = 'IDEMPOTENCY_KEY_REUSED';
    case ShiftClosed = 'SHIFT_CLOSED';
    case SaleAlreadyReversed = 'SALE_ALREADY_REVERSED';
    case VoidNotAllowed = 'VOID_NOT_ALLOWED';
    case ReturnPeriodExpired = 'RETURN_PERIOD_EXPIRED';

    // Pesanan online
    case OrderNotPayable = 'ORDER_NOT_PAYABLE';
    case OrderInvalidTransition = 'ORDER_INVALID_TRANSITION';
    case OrderExpired = 'ORDER_EXPIRED';
    case PickupCodeInvalid = 'PICKUP_CODE_INVALID';

    // Pembayaran gateway (QRIS)
    case QrisPaymentInvalid = 'QRIS_PAYMENT_INVALID';
    case QrisPaymentNotPaid = 'QRIS_PAYMENT_NOT_PAID';
    case QrisPaymentUsed = 'QRIS_PAYMENT_USED';
    case QrisPaymentPaid = 'QRIS_PAYMENT_PAID';
    case PaymentGatewayError = 'PAYMENT_GATEWAY_ERROR';
    case WebhookSignatureInvalid = 'WEBHOOK_SIGNATURE_INVALID';

    // Bisnis (docs/spec.md bagian 5)
    case StockInsufficient = 'STOCK_INSUFFICIENT';
    case WalletInsufficient = 'WALLET_INSUFFICIENT';
    case WalletEmpty = 'WALLET_EMPTY';
    case PinInvalid = 'PIN_INVALID';
    case PinLocked = 'PIN_LOCKED';
    case PinNotSet = 'PIN_NOT_SET';
    case ShiftNotOpen = 'SHIFT_NOT_OPEN';
    case ShiftAlreadyOpen = 'SHIFT_ALREADY_OPEN';
    case PaymentTotalMismatch = 'PAYMENT_TOTAL_MISMATCH';
    case PayCodeInvalid = 'PAY_CODE_INVALID';
    case PayCodeExpired = 'PAY_CODE_EXPIRED';
    case PayCodeUsed = 'PAY_CODE_USED';
    case PayCodeNotOwner = 'PAY_CODE_NOT_OWNER';
    case PosBillExpired = 'POS_BILL_EXPIRED';
    case PosBillClosed = 'POS_BILL_CLOSED';
    case MemberInactive = 'MEMBER_INACTIVE';
    case PeriodAlreadyConfirmed = 'PERIOD_ALREADY_CONFIRMED';
    case ImportAlreadyCommitted = 'IMPORT_ALREADY_COMMITTED';
    case ReconciliationMismatch = 'RECONCILIATION_MISMATCH';
    case OrderNotCancellable = 'ORDER_NOT_CANCELLABLE';
    case SupervisorAuthFailed = 'SUPERVISOR_AUTH_FAILED';
    case LastAdminRequired = 'LAST_ADMIN_REQUIRED';
    case UserHasOpenShift = 'USER_HAS_OPEN_SHIFT';
    case MemberDeceased = 'MEMBER_DECEASED';

    // Kredit belanja
    case StoreCreditLimitExceeded = 'STORE_CREDIT_LIMIT_EXCEEDED';
    case StoreCreditOverdue = 'STORE_CREDIT_OVERDUE';
    case StoreCreditHasPayments = 'STORE_CREDIT_HAS_PAYMENTS';
    case StoreCreditInvalidStatus = 'STORE_CREDIT_INVALID_STATUS';

    // Simpan pinjam
    case LoanNotEligible = 'LOAN_NOT_ELIGIBLE';
    case LoanInvalidStatus = 'LOAN_INVALID_STATUS';
    case SavingsAlreadyReversed = 'SAVINGS_ALREADY_REVERSED';
    case SavingsInsufficient = 'SAVINGS_INSUFFICIENT';
    case PeriodAlreadyPosted = 'PERIOD_ALREADY_POSTED';
    case PeriodNotOpen = 'PERIOD_NOT_OPEN';

    // API bridging (PUSKOPAD)
    case IntegrationUnauthenticated = 'INTEGRATION_UNAUTHENTICATED';
    case IntegrationForbiddenIp = 'INTEGRATION_FORBIDDEN_IP';
    case IntegrationScopeMissing = 'INTEGRATION_SCOPE_MISSING';
    case IntegrationDisabled = 'INTEGRATION_DISABLED';
    case PeriodNotClosed = 'PERIOD_NOT_CLOSED';
}
