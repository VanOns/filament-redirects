<?php

namespace VanOns\FilamentRedirects\Models;

use Carbon\Carbon;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use VanOns\FilamentRedirects\Enums\DestinationHealth;
use VanOns\FilamentRedirects\Enums\Keys;
use VanOns\FilamentRedirects\Enums\Type;
use VanOns\FilamentRedirects\Helpers\RedirectHelper;

/**
 * @property int $id
 * @property string|null $scope
 * @property string $from
 * @property string|null $to
 * @property int $status_code
 * @property bool $include_headers
 * @property bool $include_query
 * @property int $hits
 * @property Carbon $last_hit
 * @property bool $active
 * @property int|null $priority
 * @property Type $type
 * @property string|null $category
 * @property string|null $title
 * @property DestinationHealth|null $destination_health
 * @property int|null $destination_status
 * @property string|null $destination_error
 * @property Carbon|null $destination_checked_at
 */
class Redirect extends Model
{
    use SoftDeletes;

    /**
     * A `$1` or `${1}` in the destination of a `match` redirect.
     */
    public const GROUP_REFERENCE = '/\$(?:(\d+)|\{(\d+)\})/';

    /**
     * The columns that hold the result of the last destination check.
     */
    public const DESTINATION_CHECK = ['destination_health', 'destination_status', 'destination_error', 'destination_checked_at'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'destination_checked_at' => 'datetime',
            'destination_health' => DestinationHealth::class,
            'destination_status' => 'integer',
            'hits' => 'integer',
            'include_headers' => 'boolean',
            'include_query' => 'boolean',
            'last_hit' => 'datetime',
            'priority' => 'integer',
            'status_code' => 'integer',
            'type' => Type::class,
        ];
    }

    public function hit(): bool
    {
        return $this->update([
            'hits' => ++$this->hits,
            'last_hit' => now(),
        ]);
    }

    /**
     * @param Builder<Redirect> $query
     * @return Builder<Redirect>
     *
     * @throws InvalidArgumentException
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', '=', true);
    }

    /**
     * Does nothing when scopes are off.
     *
     * @param Builder<Redirect> $query
     * @return Builder<Redirect>
     */
    public function scopeForScope(Builder $query, ?string $scope): Builder
    {
        if (!RedirectHelper::scopesEnabled()) {
            return $query;
        }

        $column = $query->qualifyColumn('scope');

        return $scope === null ? $query->whereNull($column) : $query->where($column, $scope);
    }

    /**
     * Build the PCRE pattern for a `match` redirect. Only the delimiter is escaped, the rest of
     * the stored value stays the regex the admin wrote.
     */
    public static function pattern(string $from): string
    {
        return '#' . str_replace('#', '\#', $from) . '#';
    }

    public function matches(string $path): bool
    {
        return match ($this->type) {
            Type::Static => $this->from === $path,
            Type::Match => $this->matchesPattern($path) && $this->staysWithinItsDestination($path),
            Type::Replace => str_contains($path, $this->from) && $this->staysWithinItsDestination($path),
        };
    }

    /**
     * Whether the destination for the path leaves this site only for the host its `to` names. Part of a match or
     * replace destination comes from the request, so `^nl/(.*)$` to `$1` must not send `/nl/https://evil.test` off-site.
     */
    private function staysWithinItsDestination(string $path): bool
    {
        $origin = self::origin((string)$this->destinationFor($path));

        return $origin === null || $origin === self::origin((string)preg_replace(self::GROUP_REFERENCE, '', (string)$this->to));
    }

    /**
     * The scheme and host a destination leaves this site for, or null for a path on this site, read the way the
     * redirector reads it.
     */
    private static function origin(string $url): ?string
    {
        if (!app(UrlGenerator::class)->isValidUrl($url)) {
            return null;
        }

        $parts = parse_url($url) ?: [];

        return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    }

    private function matchesPattern(string $path): bool
    {
        $result = @preg_match(self::pattern($this->from), $path);

        // a pattern that does not compile is skipped, the other redirects still get evaluated
        if ($result === false) {
            Log::warning('Redirect has an invalid regular expression.', [
                'redirect' => $this->id,
                'error' => preg_last_error_msg(),
            ]);

            return false;
        }

        return $result === 1;
    }

    /**
     * @throws BindingResolutionException
     */
    public function createUrl(?string $path = null): ?string
    {
        return $this->destinationWithQuery($path ?? request()->path(), request()->getQueryString()) ?? url('/');
    }

    /**
     * Where a visitor to the given URL or path is sent, or null when this redirect does not match it.
     *
     * @throws BindingResolutionException
     */
    public function resolve(string $url): ?string
    {
        // the same path a request gets: `/` for the home page, without slashes around anything else
        $path = trim((string)parse_url($url, PHP_URL_PATH), '/');
        $path = $path === '' ? '/' : $path;

        if (!$this->matches($path)) {
            return null;
        }

        return $this->destinationWithQuery($path, parse_url($url, PHP_URL_QUERY) ?: null) ?? url('/');
    }

    /**
     * The URL a destination check requests, or null when the destination depends on the visited URL or the base URL
     * of its scope is unknown.
     */
    public function checkableDestination(): ?string
    {
        $to = (string)$this->to;

        $dependsOnVisitedUrl = $this->type === Type::Replace
            || ($this->type === Type::Match && preg_match(self::GROUP_REFERENCE, $to) === 1);

        // while scopes are off, the app may not have the column
        $scope = RedirectHelper::scopesEnabled() ? $this->scope : null;

        return match (true) {
            $dependsOnVisitedUrl => null,
            str_starts_with($to, '//') => 'https:' . $to,
            preg_match('#^https?://#i', $to) === 1 => $to,
            // mailto:, tel: and the like are no page to request
            app(UrlGenerator::class)->isValidUrl($to) => null,
            $scope !== null && RedirectHelper::scopeBaseUrl($scope, forChecks: true) === null => null,
            default => RedirectHelper::url($to, forChecks: true, scope: $scope),
        };
    }

    private function destinationWithQuery(string $path, ?string $query): ?string
    {
        $url = $this->destinationFor($path);

        return $this->include_query ? self::withQuery($url, $query) : $url;
    }

    public function destinationFor(string $path): ?string
    {
        return match ($this->type) {
            Type::Static => $this->to,
            Type::Match => $this->fillCapturedGroups($path),
            Type::Replace => str_replace($this->from, (string)$this->to, $path),
        };
    }

    /**
     * Fill `$1` or `${1}` in the destination with what that group of the pattern captured.
     */
    private function fillCapturedGroups(string $path): ?string
    {
        if ($this->to === null || @preg_match(self::pattern($this->from), $path, $groups, PREG_UNMATCHED_AS_NULL) !== 1) {
            return $this->to;
        }

        // a reference past the groups of the pattern stays as written, so a destination with a literal `$5` keeps working
        return preg_replace_callback(
            self::GROUP_REFERENCE,
            function (array $reference) use ($groups): string {
                $group = (int)($reference[1] ?? $reference[2]);

                return array_key_exists($group, $groups) ? (string)$groups[$group] : (string)$reference[0];
            },
            $this->to,
            flags: PREG_UNMATCHED_AS_NULL,
        );
    }

    // The query goes in front of a fragment, or the browser reads it as part of the fragment.
    private static function withQuery(?string $url, ?string $query): ?string
    {
        if (empty($query)) {
            return $url;
        }

        $url = (string)$url;
        $fragment = str_contains($url, '#') ? '#' . Str::after($url, '#') : '';
        $url = Str::before($url, '#');

        return $url . (str_contains($url, '?') ? '&' : '?') . $query . $fragment;
    }

    /**
     * Also forgets the scope the redirect moved away from.
     */
    public function forgetCache(): void
    {
        $scopes = RedirectHelper::scopesEnabled() ? array_unique([$this->scope, $this->getOriginal('scope')]) : [null];

        foreach ($scopes as $scope) {
            Cache::forget(Keys::cacheFor($scope));
        }
    }

    protected static function booted(): void
    {
        static::creating(function (Redirect $redirect) {
            if ($redirect->priority === null) {
                $redirect->priority = Redirect::query()->max('priority') + 1;
            }
        });

        static::created(function (Redirect $redirect) {
            $redirect->forgetCache();
        });

        static::updating(function (Redirect $redirect) {
            // the result of a check says nothing about a destination it did not request
            if ($redirect->isDirty(['to', 'type'])) {
                $redirect->forceFill(array_fill_keys(self::DESTINATION_CHECK, null));
            }
        });

        static::updated(function (Redirect $redirect) {
            $changed = array_diff(array_keys($redirect->getChanges()), ['hits', 'last_hit', 'updated_at', ...self::DESTINATION_CHECK]);
            if (empty($changed)) {
                return;
            }

            $redirect->forgetCache();
        });

        static::deleted(function (Redirect $redirect) {
            $redirect->forgetCache();
        });

        static::restored(function (Redirect $redirect) {
            $redirect->forgetCache();
        });
    }
}
