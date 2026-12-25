<?php

namespace App\Providers;

use App\Enums\ErrorCode;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\IntegrationClient;
use App\Models\Loan;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\Rank;
use App\Models\SalaryTopupBatch;
use App\Models\Sale;
use App\Models\SaleReversal;
use App\Models\Satker;
use App\Models\SavingsAccount;
use App\Models\SavingsLoanPosting;
use App\Models\StockAdjustment;
use App\Models\Stocktake;
use App\Models\StoreCredit;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WorkUnit;
use App\Payments\FakeGateway;
use App\Payments\MidtransGateway;
use App\Payments\PaymentGateway;
use App\Policies\AdminOnlyPolicy;
use App\Policies\MasterDataPolicy;
use App\Support\BridgingApi;
use App\Support\ProductionGuard;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, function (Application $app) {
            return match (config('koperasi.payments.gateway')) {
                'midtrans' => new MidtransGateway(
                    (string) config('koperasi.payments.midtrans.server_key'),
                    (bool) config('koperasi.payments.midtrans.is_production'),
                    (string) config('koperasi.payments.midtrans.qris_acquirer'),
                ),
                'fake' => $app->isProduction()
                    ? throw new LogicException('Gateway tiruan tidak boleh dipakai di production; atur PAYMENT_GATEWAY.')
                    : new FakeGateway($app->make(Repository::class)),
                default => throw new LogicException('PAYMENT_GATEWAY tidak dikenal.'),
            };
        });

        $this->app->when(MiddlewareAuthSecurityStrategy::class)
            ->needs(SecurityScheme::class)
            ->give(fn () => SecurityScheme::apiKey('cookie', 'koperasi_session'));
    }

    public function boot(): void
    {
        ProductionGuard::enforce($this->app);

        foreach ([WorkUnit::class, Category::class, Unit::class, Rank::class, Satker::class] as $model) {
            Gate::policy($model, MasterDataPolicy::class);
        }

        foreach ([Supplier::class, Purchase::class, Stocktake::class, Wallet::class, SalaryTopupBatch::class, AuditLog::class, User::class, SavingsAccount::class, Loan::class, SavingsLoanPosting::class, IntegrationClient::class, StoreCredit::class] as $model) {
            Gate::policy($model, AdminOnlyPolicy::class);
        }

        Gate::define('viewReports', fn (User $user) => $user->hasRole(Role::Admin->value));
        // Scramble membuka semua dokumentasi di APP_ENV=local. Instans dev dibuka untuk PUSKOPAD, jadi di sana hanya
        // kontrak bridging yang bisa dibuka, bukan API internal di /docs/api.
        Gate::define('viewApiDocs', fn (?User $user = null) => config('koperasi.api_docs_enabled') === true
            && request()->is('docs/bridging', 'docs/bridging.json'));

        // Nama pendek untuk referensi mutasi stok dan saldo yang tampil di API (kartu stok).
        Relation::morphMap([
            'import_batch' => ImportBatch::class,
            'order' => Order::class,
            'purchase' => Purchase::class,
            'salary_topup_batch' => SalaryTopupBatch::class,
            'sale' => Sale::class,
            'sale_reversal' => SaleReversal::class,
            'savings_loan_posting' => SavingsLoanPosting::class,
            'stock_adjustment' => StockAdjustment::class,
            'stocktake' => Stocktake::class,
        ]);

        RateLimiter::for('login', function (Request $request) {
            $username = Str::lower($request->string('username')->value());

            return Limit::perMinute(5)->by($username.'|'.$request->ip());
        });

        // Penjualan, void, dan retur per pengguna: cukup longgar untuk kasir sibuk, menahan skrip liar.
        RateLimiter::for('sales', fn (Request $request) => Limit::perMinute(60)->by((string) $request->user()?->getAuthIdentifier()));

        // Pemakaian PIN saldo (selain penguncian per dompet) dan operasi saldo di kasir.
        RateLimiter::for('pin', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('wallet-pos', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()?->getAuthIdentifier()));

        // QRIS kasir dan notifikasi gateway (per IP; gateway mengirim ulang bila ditolak).
        RateLimiter::for('orders', fn (Request $request) => Limit::perMinute(20)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('loans', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('reports', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()?->getAuthIdentifier()));
        // Unduhan Excel/PDF dirender di server (PDF bisa ratusan MB memori): dibatasi per pengguna. JSON/CSV tidak.
        RateLimiter::for('documents', fn (Request $request) => in_array($request->query('format'), ['xlsx', 'pdf'], true)
            ? Limit::perMinute(10)->by((string) $request->user()?->getAuthIdentifier())
            : Limit::none());
        RateLimiter::for('qris', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(120)->by((string) $request->ip()));
        // API bridging per klien integrasi (dijalankan setelah token dan IP diperiksa).
        RateLimiter::for('bridging', fn (Request $request) => Limit::perMinute((int) config('koperasi.bridging.rate_per_minute'))
            ->by('bridging|'.(BridgingApi::client($request)->id ?? $request->ip())));

        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $this->useApiErrorSchemaForErrors($openApi);
            $this->addRequestIdHeader($openApi);
        });

        // Kontrak API bridging terpisah (docs/bridging-openapi.json; `composer openapi` mengekspor keduanya).
        // Dibuat setelah konfigurasi bawaan agar ikut memakai skema error dan header X-Request-Id yang sama.
        Scramble::registerApi('bridging', [
            'api_path' => BridgingApi::PREFIX,
            'export_path' => 'docs/bridging-openapi.json',
            'info' => [
                'version' => BridgingApi::VERSION,
                'description' => 'API baca-saja untuk PUSKOPAD. Autentikasi: header `Authorization: Bearer <token>` milik klien integrasi; IP pemanggil harus terdaftar. Rincian: docs/RENCANA-BRIDGING.md dan docs/CHANGELOG-BRIDGING.md.',
            ],
            'security_strategy' => null,
        ])
            ->withDocumentTransformers(function (OpenApi $openApi) {
                $openApi->secure(SecurityScheme::http('bearer'));
                $this->addBridgingErrors($openApi);
                $this->useApiErrorSchemaForErrors($openApi);
                $this->addRequestIdHeader($openApi);
            })
            ->expose(ui: 'docs/bridging', document: 'docs/bridging.json');
    }

    /**
     * Scramble menulis respons error dengan bentuk bawaan Laravel; samakan dengan
     * format yang benar-benar dikirim ApiExceptionRenderer.
     */
    private function useApiErrorSchemaForErrors(OpenApi $openApi): void
    {
        $errorSchema = Schema::fromType($openApi->components->addSchema('ApiError', Schema::fromType($this->apiErrorType())));

        $responses = array_values($openApi->components->responses);

        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($operation->responses ?? [] as $response) {
                    $responses[] = $response;
                }
            }
        }

        foreach ($responses as $response) {
            if ($response instanceof Response && (int) $response->code >= 400) {
                $response->setContent('application/json', $errorSchema);
            }
        }
    }

    /**
     * Middleware `AssignRequestId` menambahkan `X-Request-Id` ke setiap respons.
     */
    private function addRequestIdHeader(OpenApi $openApi): void
    {
        $header = $openApi->components->addHeader('X-Request-Id', new Header(
            description: 'ID permintaan untuk menelusuri log; sama dengan header permintaan `X-Request-Id` bila formatnya valid, '
                .'selain itu dibuat server. Sertakan saat melaporkan masalah.',
            required: true,
            schema: Schema::fromType(new StringType),
        ));

        $responses = array_values($openApi->components->responses);
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($operation->responses ?? [] as $response) {
                    $responses[] = $response;
                }
            }
        }

        foreach ($responses as $response) {
            if ($response instanceof Response) {
                $response->addHeader('X-Request-Id', $header);
            }
        }
    }

    /**
     * Penolakan dari middleware grup `bridging` berlaku di setiap endpoint, tetapi tidak terbaca Scramble. Begitu pula
     * 404 untuk endpoint yang mencari data menurut parameter path.
     */
    private function addBridgingErrors(OpenApi $openApi): void
    {
        $errors = [
            401 => '`INTEGRATION_UNAUTHENTICATED`: token tidak ada, tidak dikenal, dicabut, kedaluwarsa, atau kliennya dicabut.',
            403 => '`INTEGRATION_FORBIDDEN_IP`: IP pemanggil tidak terdaftar; `INTEGRATION_SCOPE_MISSING`: token tidak punya cakupan endpoint ini.',
            429 => '`TOO_MANY_REQUESTS`: melewati batas permintaan per menit (`BRIDGING_RATE_PER_MINUTE`), atau terlalu banyak panggilan ditolak dari IP ini; lihat header `Retry-After`.',
            503 => '`INTEGRATION_DISABLED`: API integrasi sedang dimatikan oleh koperasi.',
        ];

        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($errors as $code => $description) {
                    $operation->addResponse(Response::make($code)->setDescription($description));
                }
                if (str_contains($path->path, '{')) {
                    $operation->addResponse(Response::make(404)->setDescription('`NOT_FOUND`: data tidak ditemukan.'));
                }
            }
        }
    }

    private function apiErrorType(): ObjectType
    {
        $codes = array_map(fn (ErrorCode $code) => $code->value, ErrorCode::cases());

        return (new ObjectType)
            ->addProperty('message', (new StringType)->setDescription('Pesan untuk ditampilkan ke pengguna.'))
            ->addProperty('code', (new StringType)->enum($codes)->setDescription('Kode error stabil.'))
            ->addProperty('errors', (new ObjectType)
                ->additionalProperties((new ArrayType)->setItems(new StringType))
                ->setDescription('Pesan per field; hanya ada pada error validasi.'))
            ->setRequired(['message', 'code']);
    }
}
