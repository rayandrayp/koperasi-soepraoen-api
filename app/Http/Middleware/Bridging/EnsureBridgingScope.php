<?php

namespace App\Http\Middleware\Bridging;

use App\Enums\BridgingScope;
use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Support\BridgingApi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `bridging.scope:members` dsb.: token harus punya ability `bridging:<cakupan>`.
 */
class EnsureBridgingScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $ability = BridgingScope::from($scope)->ability();

        if (BridgingApi::token($request)?->can($ability) !== true) {
            throw new BusinessException(ErrorCode::IntegrationScopeMissing, "Token tidak memiliki cakupan {$scope}.", 403);
        }

        return $next($request);
    }
}
