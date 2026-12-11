<?php

namespace App\Providers;

use App\Enums\ErrorCode;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleReversal;
use App\Models\StockAdjustment;
use App\Models\Stocktake;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\Wallet;
use App\Models\WorkUnit;
use App\Policies\AdminOnlyPolicy;
use App\Policies\MasterDataPolicy;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach ([WorkUnit::class, Category::class, Unit::class] as $model) {
            Gate::policy($model, MasterDataPolicy::class);
        }

        foreach ([Supplier::class, Purchase::class, Stocktake::class, Wallet::class] as $model) {
            Gate::policy($model, AdminOnlyPolicy::class);
        }

        // Nama pendek untuk referensi mutasi stok yang tampil di API (kartu stok).
        Relation::morphMap([
            'import_batch' => ImportBatch::class,
            'purchase' => Purchase::class,
            'sale' => Sale::class,
            'sale_reversal' => SaleReversal::class,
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

        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $this->useApiErrorSchemaForErrors($openApi);
        });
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
