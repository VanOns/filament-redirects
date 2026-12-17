<?php

namespace VanOns\FilamentRedirects\Helpers;

use Closure;
use Illuminate\Http\Request;

class RedirectHelper
{
    /**
     * @var (Closure(Request): (string|null))|null
     */
    private static ?Closure $scopeResolver = null;

    /**
     * @var (Closure(string): (string|null))|null
     */
    private static ?Closure $baseUrlResolver = null;

    public static function getBaseUrl(bool $forChecks = false, ?string $scope = null): string
    {
        $baseUrl = $scope === null ? null : self::scopeBaseUrl($scope, $forChecks);

        if (empty($baseUrl) && $forChecks) {
            $baseUrl = config('filament-redirects.checks.base_url');
        }

        if (empty($baseUrl)) {
            $baseUrl = config('filament-redirects.base_url') ?? config('app.url');
        }

        return rtrim((string)$baseUrl, '/');
    }

    public static function url(string $path, bool $forChecks = false, ?string $scope = null): string
    {
        return self::getBaseUrl($forChecks, $scope) . '/' . ltrim($path, '/');
    }

    /**
     * Turns scopes on. Pass null to turn them off again.
     *
     * @param (Closure(Request): (string|null))|null $resolver
     */
    public static function resolveScopeUsing(?Closure $resolver): void
    {
        self::$scopeResolver = $resolver;
    }

    /**
     * Only needed for scheduled destination checks, or for a panel that is not on the domain of its site.
     *
     * @param (Closure(string): (string|null))|null $resolver
     */
    public static function baseUrlUsing(?Closure $resolver): void
    {
        self::$baseUrlResolver = $resolver;
    }

    public static function scopesEnabled(): bool
    {
        return self::$scopeResolver !== null;
    }

    public static function currentScope(?Request $request = null): ?string
    {
        return self::$scopeResolver === null ? null : (self::$scopeResolver)($request ?? request());
    }

    /**
     * Null when the base URL of the scope is unknown. Checks never take it from the request, as its host can be forged.
     */
    public static function scopeBaseUrl(string $scope, bool $forChecks = false): ?string
    {
        $baseUrl = self::$baseUrlResolver === null ? null : (self::$baseUrlResolver)($scope);

        if (empty($baseUrl) && !$forChecks && self::currentScope() === $scope) {
            $baseUrl = request()->getSchemeAndHttpHost();
        }

        return empty($baseUrl) ? null : rtrim($baseUrl, '/');
    }
}
