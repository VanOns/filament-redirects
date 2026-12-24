## Filament Redirects (`van-ons/filament-redirects`)

Manages HTTP redirects through a Filament resource. Ships an Eloquent-backed `redirects` table, a Filament resource for CRUD, a `RedirectMiddleware` that runs on every request, and a `RedirectAction` you can invoke manually. Three redirect types: `static` (exact path), `match` (regex), `replace` (substring swap). Service provider is auto-registered.

### Setup

@verbatim
<code-snippet name="Install + publish migrations" lang="bash">
composer require van-ons/filament-redirects
php artisan vendor:publish --tag=filament-redirects-migrations
php artisan migrate
</code-snippet>
@endverbatim

@verbatim
<code-snippet name="Register the Filament plugin" lang="php">
use Filament\Panel;
use Filament\PanelProvider;
use VanOns\FilamentRedirects\RedirectsPlugin;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->plugin(
            RedirectsPlugin::make()->navigationGroup('Settings')
        );
    }
}
</code-snippet>
@endverbatim

### Public API

| Class | Purpose |
|-------|---------|
| `VanOns\FilamentRedirects\RedirectsPlugin` | Filament plugin. `::make()`, `->navigationGroup(?string)` |
| `VanOns\FilamentRedirects\Models\Redirect` | Eloquent model. Fields: `from`, `to`, `type`, `status_code`, `include_headers`, `include_query`, `priority`, `hits`, `last_hit`, `active`, plus `scope` when scopes are on. Soft-deletes. Has `active()` and `forScope(?string)` query scopes (`forScope` does nothing while scopes are off). |
| `VanOns\FilamentRedirects\Enums\Type` | `Type::Static`, `Type::Match`, `Type::Replace` |
| `VanOns\FilamentRedirects\Actions\RedirectAction` | Invokable. `(new RedirectAction)()` returns `RedirectResponse\|Redirector\|null`. Optional ctor args: `?string $path, ?array $headers, ?Request $request`. |
| `VanOns\FilamentRedirects\Middleware\RedirectMiddleware` | Pushed to the global stack when `add_middleware=true`. |
| `VanOns\FilamentRedirects\Controllers\RedirectController` | Invokable controller wrapping `RedirectAction`; `abort(404)` on no match. |
| `VanOns\FilamentRedirects\Rules\NotSelfRedirect` | Validation rule. Ctor: `?string $from`. Apply to the `to` field. |
| `VanOns\FilamentRedirects\Rules\NoCircularRedirect` | Validation rule. Ctor: `?string $from, ?string $scope = null`. Walks the active redirects of that scope to detect cycles. Apply to `to`. |
| `VanOns\FilamentRedirects\Filament\Imports\RedirectImporter` | Filament Importer used by the resource's `ImportAction`. |
| `VanOns\FilamentRedirects\Filament\Actions\OpenAction` | Filament action that opens a path in a new tab; reads the field's state for the URL. |
| `VanOns\FilamentRedirects\Enums\Keys` | `Keys::cacheFor(?string $scope)` → cache key for the match and replace redirects of a scope (`redirector-models`, or `redirector-models:{scope}`). |
| `VanOns\FilamentRedirects\Helpers\RedirectHelper` | `resolveScopeUsing(?Closure)` (turns scopes on), `baseUrlUsing(?Closure)`, `scopesEnabled()`, `currentScope(?Request)`, `scopeBaseUrl($scope, $forChecks)`, `getBaseUrl(bool $forChecks = false, ?string $scope = null)`, `url($path, $forChecks, $scope)`. |
| `VanOns\FilamentRedirects\Enums\DestinationHealth` | Result of a destination check: `Healthy` (2xx), `Blocked` (401/403/429), `Broken` (anything else, or no answer). Stored on `Redirect::$destination_health`, null when not checked. |
| `VanOns\FilamentRedirects\Actions\CheckDestinationAction` | Invokable. `(new CheckDestinationAction($redirect))()` requests the destination, stores the result and returns the `DestinationHealth`, or null when the destination depends on the visited URL. |
| `VanOns\FilamentRedirects\Jobs\CheckDestination` | Queued, unique per redirect. Runs `CheckDestinationAction`. |
| `VanOns\FilamentRedirects\Events\DestinationBroken` | Dispatched when a check finds a destination broken, once until it works again. Carries `$redirect`. |
| `filament-redirects:check` | Artisan command. Queues a check per active checkable redirect. `--id=*` to limit, `--sync` to check right away. |

### Config (`config/filament-redirects.php`)

| Key | Default | Notes |
|-----|---------|-------|
| `add_middleware` | `true` | Auto-pushes `RedirectMiddleware` to the HTTP kernel. Env: `FILAMENT_REDIRECTS_ADD_MIDDLEWARE`. |
| `add_route` | `false` | Registers a `Route::fallback(RedirectAction::class)`. Env: `FILAMENT_REDIRECTS_ADD_ROUTE`. |
| `status_codes` | `[301, 302, 303, 307, 308]` | Allowed values in the form select + importer. |
| `default_status_code` | `301` | Default selected in the form (DB default is set in the migration). |
| `cache.enabled` | `false` | Caches the active match and replace redirects; static redirects are looked up by path. |
| `cache.ttl` | `60` | Seconds. Auto-invalidated on model `created/updated/deleted/restored`. |
| `checks.enabled` | `false` | Destination checks: schedules the command and shows the results in the resource. Env: `FILAMENT_REDIRECTS_CHECKS_ENABLED`. |
| `checks.schedule` | `'0 3 * * *'` | Cron expression. `null` to schedule `filament-redirects:check` yourself. |
| `checks.queue` | `null` | Queue for the check jobs. |
| `checks.timeout` | `10` | Seconds per request. |
| `checks.base_url` | `null` | Host for checking relative destinations instead of `app.url` or `filament-redirects.base_url`. |
| `checks.user_agent` | `Mozilla/5.0 (compatible; FilamentRedirects; …)` | Sent by the checks. Requests with it do not count as a hit. |
| `base_url` | `null` | Host for relative destinations instead of `app.url`. |

Publish tags: `filament-redirects-migrations`, `filament-redirects-config`, `filament-redirects-lang`. The `vanons-` tags from before v2.7 still work. Publishing the migrations again only adds the ones the app does not have yet.

### Scopes (optional)

Only for an app that serves several sites (a main site and a careers site, say) and wants separate redirects per site. Off by default; don't add it unless the user asks for redirects per site or domain. The `scope` column ships with the normal migrations; while scopes are off, the package does not use it.

Turning them on: make sure the migrations have run, set `RedirectHelper::resolveScopeUsing(fn (Request $request): ?string => ...)` in a service provider's `boot()`, and register `RedirectsPlugin` on the panel of each site. There is no config for scopes. Redirects without a scope (`null`) belong to the main site; scopes never share redirects. For the full setup, load the `filament-redirects-scopes` skill.

### Conventions

- **Default to the middleware**, not `add_route`. The fallback route only fires when no other route matches; the middleware runs on every request and catches existing-but-404 routes.
- For manual integration in a controller/route, invoke `RedirectAction` directly — do not re-implement type matching:
  @verbatim
  <code-snippet name="Manual integration" lang="php">
  use VanOns\FilamentRedirects\Actions\RedirectAction;

  $redirect = (new RedirectAction)();
  if ($redirect) {
      return $redirect;
  }
  abort(404);
  </code-snippet>
  @endverbatim
- Trim leading/trailing slashes when writing `from` and `to` — that's what the importer and the form do (`str_contains`/regex matching is path-relative, no leading slash).
- When building custom forms that write to the `Redirect` model, apply both `NotSelfRedirect` and `NoCircularRedirect` to the `to` field, passing the current `from` value.
- The `priority` column is auto-set on create (`max(priority) + 1`) when null. Reorder via the resource's drag handle, or set explicitly.
- Don't rename or override the `redirects` table without also overriding `Redirect::$table` — the action queries it directly.
- When importing many redirects programmatically with `cache.enabled=true`, prefer creating in a single batch then `Cache::forget(Keys::cacheFor($scope))` once, rather than one-by-one.
- With scopes on, set `scope` yourself when creating a `Redirect` in code (seeders, jobs): only the panel's create page and importer fill it in. Query with `forScope($scope)`, and pass the scope to `NoCircularRedirect`. Do not add a global scope to `Redirect`.
- Only `static` redirects and `match` redirects without `$1` in `to` are checked. Use `Redirect::checkableDestination()` to get the URL a check requests, rather than building it yourself.
- To notify someone about a broken destination, listen to `DestinationBroken`. Do not poll the `destination_health` column.
- Override the resource label by translating `filament-redirects::models/redirect.label` (singular/plural via `trans_choice`).
