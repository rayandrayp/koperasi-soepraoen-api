<?php

use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Services\LoanService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Mencocokkan respons sungguhan dengan skema `openapi.json`, agar tipe yang salah tulis (mis. angka ditulis `string`)
 * tertangkap. Yang diperiksa: tipe, field wajib, field yang tidak terdokumentasi, isi larik, dan `$ref`/`allOf`/`anyOf`.
 *
 * @param  array<mixed>  $schema
 * @param  list<string>  $errors
 */
function collectContractViolations(mixed $value, array $schema, string $path, array &$errors): void
{
    if (isset($schema['$ref'])) {
        $name = substr($schema['$ref'], strlen('#/components/schemas/'));
        collectContractViolations($value, exportedOpenApi()['components']['schemas'][$name], $path, $errors);

        return;
    }

    foreach ($schema['allOf'] ?? [] as $part) {
        collectContractViolations($value, $part, $path, $errors);
    }

    $alternatives = $schema['anyOf'] ?? $schema['oneOf'] ?? null;
    if ($alternatives !== null) {
        foreach ($alternatives as $alternative) {
            $attempt = [];
            collectContractViolations($value, $alternative, $path, $attempt);
            if ($attempt === []) {
                return;
            }
        }
        $errors[] = "{$path}: tidak cocok dengan pilihan mana pun";

        return;
    }

    if (isset($schema['type'])) {
        $types = (array) $schema['type'];
        $actual = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            $value === [] => 'empty',
            array_is_list($value) => 'array',
            default => 'object',
        };
        $matches = in_array($actual, $types, true)
            || ($actual === 'integer' && in_array('number', $types, true))
            || ($actual === 'empty' && array_intersect(['array', 'object'], $types) !== []);

        if (! $matches) {
            $errors[] = "{$path}: tertulis ".implode('|', $types).", nilainya {$actual} (".json_encode($value).')';

            return;
        }
    }

    if (! is_array($value)) {
        return;
    }

    if (array_is_list($value) && isset($schema['items'])) {
        foreach ($value as $index => $item) {
            collectContractViolations($item, $schema['items'], "{$path}[{$index}]", $errors);
        }

        return;
    }

    if (isset($schema['properties'])) {
        foreach ($schema['required'] ?? [] as $key) {
            if (! array_key_exists($key, $value)) {
                $errors[] = "{$path}.{$key}: wajib menurut kontrak, tetapi tidak ada";
            }
        }
        foreach ($value as $key => $item) {
            if (isset($schema['properties'][$key])) {
                collectContractViolations($item, $schema['properties'][$key], "{$path}.{$key}", $errors);
            } elseif (! isset($schema['additionalProperties']) && preg_match('/\.meta\.links\[\d+\]$/', $path) !== 1) {
                // `meta.links[].page` dari paginator Laravel belum ada di skema paginasi Scramble (lihat docs/ASUMSI.md).
                $errors[] = "{$path}.{$key}: tidak terdokumentasi";
            }
        }
    }
}

/**
 * Respons sukses harus sesuai skema operasi yang dicocokkan dari metode dan URI-nya.
 */
function assertMatchesContract(TestResponse $response, string $method, string $uri): void
{
    $response->assertSuccessful();
    $path = '/'.ltrim((string) parse_url(substr($uri, strlen('/api/v1')), PHP_URL_PATH), '/');

    $operation = null;
    foreach (exportedOpenApi()['paths'] as $template => $operations) {
        $pattern = '#^'.preg_replace('#\\\{[^/]+\\\}#', '[^/]+', preg_quote($template, '#')).'$#';
        if (preg_match($pattern, $path) === 1 && isset($operations[$method])) {
            $operation = $operations[$method];
            break;
        }
    }
    expect($operation)->not->toBeNull("{$method} {$path} tidak ada di openapi.json");

    $schema = $operation['responses'][(string) $response->status()]['content']['application/json']['schema'] ?? null;
    expect($schema)->not->toBeNull("{$method} {$path} {$response->status()} tanpa skema");

    $errors = [];
    collectContractViolations($response->json(), $schema, "{$method} {$path}", $errors);
    expect($errors)->toBe([]);
}

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    $this->member = memberWithSavings(1000000);
});

it('mengirim respons simpan pinjam sesuai tipe di kontrak', function () {
    $loans = app(LoanService::class);
    [$submitted] = $loans->apply($this->member, 2400000, 12, 'Renovasi rumah', (string) Str::uuid());
    $other = memberWithSavings(2000000);
    [$active] = $loans->apply($other, 1200000, 12, 'Biaya pendidikan', (string) Str::uuid());
    $active = $loans->approve($active, DisbursementMethod::Transfer, 'TRF-001', $this->admin);

    $this->actingAs($this->admin);
    $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/loans/{$active->id}/installments/pay")->assertSuccessful();
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/members/{$other->id}/savings/sukarela", ['amount' => 25000])->assertSuccessful();

    $adminGets = [
        '/api/v1/loan-rules',
        '/api/v1/loan-simulation?amount=5000000&tenor=12',
        '/api/v1/savings-loans/summary',
        '/api/v1/savings',
        "/api/v1/members/{$other->id}/savings",
        "/api/v1/members/{$other->id}/savings/transactions",
        '/api/v1/loans',
        "/api/v1/loans/{$submitted->id}",
        "/api/v1/loans/{$active->id}",
        "/api/v1/loans/{$active->id}/payoff-quote",
        '/api/v1/savings-loan-postings/next',
        '/api/v1/audit-logs/actions',
    ];
    foreach ($adminGets as $uri) {
        assertMatchesContract($this->getJson($uri), 'get', $uri);
    }

    $this->postJson('/api/v1/savings-loan-postings', ['period' => '2026-12'])->assertSuccessful();
    assertMatchesContract($this->getJson('/api/v1/savings-loan-postings/next'), 'get', '/api/v1/savings-loan-postings/next');

    $this->actingAs($other->user);
    foreach (['/api/v1/me/savings', '/api/v1/me/savings/transactions', '/api/v1/me/loans', "/api/v1/me/loans/{$active->id}"] as $uri) {
        assertMatchesContract($this->getJson($uri), 'get', $uri);
    }
});
