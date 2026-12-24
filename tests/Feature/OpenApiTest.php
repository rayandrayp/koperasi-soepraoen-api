<?php

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/**
 * Skema yang tidak dapat dipakai generator tipe frontend: larik tanpa tipe isi, dan properti tanpa tipe.
 *
 * @param  array<mixed>  $node
 * @param  list<string>  $found
 */
function findUntypedSchemas(array $node, string $path, array &$found): void
{
    if (($node['type'] ?? null) === 'array') {
        $items = $node['items'] ?? [];
        if ($items === [] || (($items['type'] ?? null) === 'string' && ! isset($items['enum']) && ! isset($items['format']))) {
            $found[] = $path;
        }
    }

    // `allOf` [ref, {type: object, required: [...]}] menandai relasi yang selalu dimuat: sah.
    if (($node['type'] ?? null) === 'object' && ! isset($node['properties']) && ! isset($node['additionalProperties']) && ! isset($node['required'])) {
        $found[] = $path;
    }

    foreach ($node['properties'] ?? [] as $name => $property) {
        if (is_array($property) && array_intersect(array_keys($property), ['type', '$ref', 'allOf', 'anyOf', 'oneOf', 'enum', 'const']) === []) {
            $found[] = "{$path}.{$name}";
        }
    }

    foreach ($node as $key => $child) {
        if (is_array($child)) {
            findUntypedSchemas($child, "{$path}.{$key}", $found);
        }
    }
}

it('menghasilkan dokumen OpenAPI yang memuat endpoint dan skema error', function () {
    $doc = exportedOpenApi();

    expect($doc['paths'])->toHaveKeys(['/auth/login', '/auth/logout', '/me', '/health'])
        ->and($doc['components']['schemas']['ApiError']['properties']['code']['enum'])->toContain('STOCK_INSUFFICIENT')
        ->and($doc['servers'][0]['url'])->toEndWith('/api/v1');
});

it('memakai cookie sesi sebagai skema keamanan', function () {
    $doc = exportedOpenApi();
    [$name] = array_keys($doc['security'][0]);

    expect($doc['components']['securitySchemes'][$name])->toBe(['type' => 'apiKey', 'in' => 'cookie', 'name' => 'koperasi_session'])
        ->and($doc['paths']['/auth/login']['post']['security'])->toBe([]);
});

it('mencantumkan versi kontrak yang sama dengan changelog', function () {
    preg_match('/^## (\d+\.\d+\.\d+) /m', (string) File::get(base_path('docs/CHANGELOG-API.md')), $match);

    expect(exportedOpenApi()['info']['version'])->toBe($match[1] ?? null);
});

it('mendokumentasikan bentuk setiap respons sukses JSON', function () {
    $doc = exportedOpenApi();
    $found = [];

    foreach ($doc['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            if (! is_array($operation) || ! isset($operation['responses'])) {
                continue;
            }
            foreach ($operation['responses'] as $status => $response) {
                $schema = $response['content']['application/json']['schema'] ?? null;
                if ((int) $status >= 300 || $schema === null) {
                    continue;
                }
                if (($schema['type'] ?? null) === 'string') {
                    $found[] = "{$method} {$path} {$status}";
                }
                findUntypedSchemas($schema, "{$method} {$path} {$status}", $found);
            }
        }
    }

    foreach ($doc['components']['schemas'] as $name => $schema) {
        findUntypedSchemas($schema, $name, $found);
    }

    // Daftar teks yang memang berisi teks (pesan kesalahan, peringatan, barcode, nama aksi audit, IP/CIDR, cakupan token).
    $textLists = [
        'get /audit-logs/actions 200.properties.data',
        'ApiError.properties.errors.additionalProperties',
        'ImportRowResource.properties.errors',
        'SalaryTopupItemResource.properties.errors',
        'SalaryTopupItemResource.properties.warnings',
        'ProductResource.properties.barcodes',
        'StoreProductRequest.properties.barcodes',
        'get /reports/sales/products 200.properties.data.items.properties.barcodes',
        'get /reports/stock 200.properties.data.items.properties.barcodes',
        'IntegrationClientResource.properties.allowed_ips',
        'StoreIntegrationClientRequest.properties.allowed_ips',
        'UpdateIntegrationClientRequest.properties.allowed_ips',
        'IntegrationTokenResource.properties.scopes',
    ];

    expect(array_values(array_diff($found, $textLists)))->toBe([]);
});

it('memakai tipe yang benar untuk field yang dilaporkan frontend', function () {
    $schemas = exportedOpenApi()['components']['schemas'];
    $type = fn (string $schema, string $property) => $schemas[$schema]['properties'][$property]['type'] ?? null;

    expect($type('MasterDataResource', 'id'))->toBe('integer')
        ->and($type('MasterDataResource', 'is_active'))->toBe('boolean')
        ->and($type('ProductResource', 'photo_url'))->toBe(['string', 'null'])
        ->and($type('CatalogProductResource', 'photo_url'))->toBe(['string', 'null'])
        ->and($type('OrderPreviewResource', 'total'))->toBe('integer')
        ->and($type('PosBillScanResource', 'wallet_amount'))->toBe('integer')
        ->and($type('PosBillScanResource', 'remaining_amount'))->toBe('integer')
        ->and($type('SavingsAccountResource', 'plafon'))->toBe('integer')
        ->and($schemas['SavingsAccountResource']['properties']['loan_eligibility']['properties']['eligible']['type'])->toBe('boolean')
        ->and($type('LoanResource', 'remaining_total'))->toBe('integer')
        ->and($type('LoanResource', 'overdue_amount'))->toBe('integer')
        ->and($schemas['LoanResource']['properties']['next_installment']['properties']['number']['type'])->toBe('integer')
        ->and($schemas['LoanPaymentResource']['properties']['installment_numbers']['items']['type'])->toBe('integer')
        ->and(array_keys($schemas['LoanSimulationResource']['properties']))->toHaveCount(8);
});

it('tidak memuat daftar bulan yang berubah tiap bulan di kontrak', function () {
    $period = exportedOpenApi()['components']['schemas']['StoreSalaryTopupRequest']['properties']['period'];

    expect($period)->not->toHaveKey('enum')
        ->and($period['pattern'] ?? null)->toBe('^\d{4}-\d{2}$');
});

it('mendeklarasikan header idempotensi pada endpoint yang mewajibkannya', function () {
    $doc = exportedOpenApi();
    $checked = 0;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var LaravelRoute $route */
        $action = $route->getActionName();
        if (! str_starts_with($route->uri(), 'api/v1/') || ! str_contains($action, '@')) {
            continue;
        }

        [$class, $method] = explode('@', $action);
        $requestClass = collect((new ReflectionMethod($class, $method))->getParameters())
            ->map(fn (ReflectionParameter $parameter) => $parameter->getType() instanceof ReflectionNamedType ? $parameter->getType()->getName() : null)
            ->first(fn (?string $type) => $type !== null && is_subclass_of($type, FormRequest::class));

        if ($requestClass === null || ! in_array(RequiresIdempotencyKey::class, class_uses_recursive($requestClass), true)) {
            continue;
        }

        $path = substr($route->uri(), strlen('api/v1'));
        foreach (array_diff($route->methods(), ['HEAD']) as $httpMethod) {
            $operation = $doc['paths'][$path][strtolower($httpMethod)];
            $header = collect($operation['parameters'] ?? [])->first(fn (array $parameter) => $parameter['in'] === 'header' && $parameter['name'] === 'Idempotency-Key');

            expect($header)->not->toBeNull("Idempotency-Key tidak dideklarasikan di {$httpMethod} {$path}")
                ->and($header['required'] ?? false)->toBeTrue();

            $success = collect($operation['responses'])->filter(fn (mixed $response, int|string $status) => (int) $status < 300);
            expect($success)->not->toBeEmpty();
            foreach ($success as $status => $response) {
                expect(array_keys($response['headers'] ?? []))->toContain('Idempotent-Replayed');
            }

            $checked++;
        }
    }

    expect($checked)->toBe(13);
});

it('mendeklarasikan X-Request-Id di semua respons', function () {
    $missing = [];

    foreach (exportedOpenApi()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            foreach (is_array($operation) ? ($operation['responses'] ?? []) : [] as $status => $response) {
                if (isset($response['$ref'])) {
                    continue;
                }
                if (! isset($response['headers']['X-Request-Id'])) {
                    $missing[] = "{$method} {$path} {$status}";
                }
            }
        }
    }

    expect($missing)->toBe([]);
});
