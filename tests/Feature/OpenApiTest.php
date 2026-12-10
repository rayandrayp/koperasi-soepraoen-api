<?php

use Illuminate\Support\Facades\File;

it('menghasilkan dokumen OpenAPI yang memuat endpoint dan skema error', function () {
    $path = storage_path('framework/testing/openapi-uji.json');
    File::ensureDirectoryExists(dirname($path));

    $this->artisan('scramble:export', ['--path' => $path])->assertSuccessful();

    $doc = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    File::delete($path);

    expect($doc['paths'])->toHaveKeys(['/auth/login', '/auth/logout', '/me', '/health'])
        ->and($doc['components']['schemas']['ApiError']['properties']['code']['enum'])->toContain('STOCK_INSUFFICIENT')
        ->and($doc['servers'][0]['url'])->toEndWith('/api/v1');
});
