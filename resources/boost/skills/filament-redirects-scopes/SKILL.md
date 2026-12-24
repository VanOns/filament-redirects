---
name: filament-redirects-scopes
description: 'Use when an app serves several sites (a main site and a careers site, a site per country, tenants) and wants separate redirects per site with filament-redirects — e.g. "redirects of the main site must not work on the careers site", "add redirects to the second panel", "redirects per domain", "scope redirects", or when the `scope` column, `RedirectHelper::resolveScopeUsing()`, `RedirectHelper::baseUrlUsing()` or `Keys::cacheFor()` come up. Not needed for an app with one site: scopes are off by default.'
---

# Filament Redirects: scopes (redirects per site)

Scopes are **optional and off by default**. Most apps have one site and never need them. Only set them up when the
user wants redirects kept apart per site or domain. The `scope` column ships with the normal migrations; while scopes
are off, the package does not use it.

## How it works

- Each redirect has a nullable `scope`. `null` is the main site; every other scope is a site of its own. Scopes never
  share redirects: a redirect without a scope does **not** work on a scoped site, and the other way around.
- The app decides the scope of each request with a resolver, set at runtime. There is no config for scopes. Setting a
  resolver turns scopes on (`RedirectHelper::scopesEnabled()`).
- The resolver runs for visitors (`RedirectMiddleware` / `RedirectAction`) and in the panel. In a panel, the resource
  only lists, edits, exports and counts the redirects of the current scope. A redirect created in the panel, or
  imported there (the import passes the scope as an option, as it runs on the queue), gets that scope.
- The open links and the "Paths on …" text use the base URL of the scope: from `baseUrlUsing()`, or else the
  request's own scheme and host when it is for that scope.
- Destination checks never take a URL from the request, as its host can be forged. A relative destination of a scope
  is only checked with `baseUrlUsing()`; without it, `checkableDestination()` returns null and the check skips it.
  `checks.base_url` only applies to the redirects without a scope.
- With `cache.enabled`, the match and replace redirects of each scope are cached under their own key:
  `Keys::cacheFor(null)` is `redirector-models`, `Keys::cacheFor('careers')` is `redirector-models:careers`. A change
  clears the key of the redirect's scope, and of its old scope when it moved.

## Setup

1. Make sure the `scope` column exists. It comes with the normal migrations; on an app that installed the package
   before v2.7, publish and run them:

   ```bash
   php artisan vendor:publish --tag=filament-redirects-migrations
   php artisan migrate
   ```

2. Set the resolver in a service provider's `boot()`. Return the scope name, or `null` for the main site. Reuse what
   the app already knows about its sites (an enum, a tenant, a site resolved by middleware) rather than repeating
   domains:

   ```php
   use Illuminate\Http\Request;
   use VanOns\FilamentRedirects\Helpers\RedirectHelper;

   RedirectHelper::resolveScopeUsing(
       fn (Request $request): ?string => $request->getHost() === config('app.careers_domain') ? 'careers' : null
   );
   ```

3. Only when needed, set the base URL per scope: for destination checks of relative destinations, or when the panel
   is not on the domain of its site (one admin domain for several sites):

   ```php
   RedirectHelper::baseUrlUsing(
       fn (string $scope): ?string => $scope === 'careers' ? 'https://' . config('app.careers_domain') : null
   );
   ```

4. Register the plugin on the panel of each site that manages redirects:

   ```php
   $panel->plugin(RedirectsPlugin::make());
   ```

Existing redirects keep `scope = null`, so after setup they belong to the main site.

### Writing the resolver

- It must give the same scope in the panel as on the site that panel manages, or editors create redirects that never
  reach their site.
- Reuse a helper the app already has, even one that reads `request()` instead of the `$request` passed in:
  `fn (): ?string => SiteScope::current()?->value`. Both are the same request, unless code calls `RedirectAction` with
  another one.
- It runs on every request, and several times per row in the panel's list. Put a database lookup in `once()` or
  `Cache::remember()`, but only the lookup: the panel may set its tenant after the first call.
- In queued jobs and commands there is no real request: return `null` there, never a guess.

Examples:

```php
// Filament tenancy: tenant from the panel, or from the domain on the site
RedirectHelper::resolveScopeUsing(function (Request $request): ?string {
    $tenant = Filament::getTenant() ?? once(fn () => Tenant::firstWhere('domain', $request->getHost()));

    return $tenant?->slug;
});

// A site per country, with the domains in the database
RedirectHelper::resolveScopeUsing(
    fn (Request $request): ?string => once(fn () => Country::firstWhere('domain', $request->getHost())?->code)
);
```

## Working with scoped redirects in code

Only the panel's create page and the importer fill in `scope`. In seeders, jobs and commands, set it yourself:

```php
use VanOns\FilamentRedirects\Enums\Type;
use VanOns\FilamentRedirects\Models\Redirect;

Redirect::create([
    'scope' => 'careers', // null for the main site
    'from' => 'old-vacancy',
    'to' => 'vacancies',
    'type' => Type::Static,
    'status_code' => 301,
    'active' => true,
]);

Redirect::query()->forScope('careers')->active()->get();
Redirect::query()->forScope(null)->get(); // the main site
```

- `forScope()` does nothing while scopes are off, so it is safe in code that runs in apps without scopes.
- `RedirectHelper::currentScope()` gives the scope of the current request; pass a `Request` for another one.
- Custom forms: pass the scope to the circular check, so it only follows that site's redirects:
  `new NoCircularRedirect($get('from'), RedirectHelper::currentScope())`.
- After `Redirect::insert()` or `DB::table('redirects')` writes (no model events), clear the cache of each scope you
  wrote to: `Cache::forget(Keys::cacheFor('careers'))`.
- `RedirectHelper::url($path, scope: 'careers')` builds a URL on a scope's site.

## Don't

- Don't set up scopes for an app with one site.
- Don't add a global scope to `Redirect` to separate sites. Queued imports, the `filament-redirects:check` command and
  jobs have no request to read the site from; the package scopes its queries explicitly instead.
- Don't swap `RedirectMiddleware` or copy `RedirectAction` to get a cache per site: the cache key already includes the
  scope.
- Don't set a resolver before the `scope` column exists: every redirect query then fails on the missing column.
- Don't build a base URL from the request in `baseUrlUsing()`: checks use it, and a request's host can be forged.
- Don't expect a redirect without a scope to work as a fallback on the scoped sites. Create it in each scope that
  needs it.
