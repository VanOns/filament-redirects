<?php

namespace VanOns\FilamentRedirects\Enums;

enum Keys: string
{
    case Cache = 'redirector-models';

    public static function cacheFor(?string $scope): string
    {
        return $scope === null ? self::Cache->value : self::Cache->value . ':' . $scope;
    }
}
