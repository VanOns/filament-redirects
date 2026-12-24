<?php

use Filament\Actions\Imports\Models\Import;
use Filament\FilamentServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Livewire\LivewireServiceProvider;
use VanOns\FilamentRedirects\Actions\RedirectAction;
use VanOns\FilamentRedirects\Enums\Keys;
use VanOns\FilamentRedirects\Enums\Type;
use VanOns\FilamentRedirects\Filament\Imports\RedirectImporter;
use VanOns\FilamentRedirects\Filament\Resources\RedirectResource;
use VanOns\FilamentRedirects\Helpers\RedirectHelper;
use VanOns\FilamentRedirects\Models\Redirect;
use VanOns\FilamentRedirects\Rules\NoCircularRedirect;

beforeEach(function () {
    config()->set('app.url', 'https://main.test');
    RedirectHelper::resolveScopeUsing(fn (Request $request): ?string => $request->getHost() === 'careers.test' ? 'careers' : null);
});

afterEach(function () {
    RedirectHelper::resolveScopeUsing(null);
    RedirectHelper::baseUrlUsing(null);
    Model::shouldBeStrict(false);
});

function scopedRedirect(array $attributes): Redirect
{
    return Redirect::create([...['type' => Type::Static, 'status_code' => 301, 'active' => true, 'include_headers' => false, 'include_query' => false], ...$attributes]);
}

function redirectOn(string $host, string $path): ?string
{
    return (new RedirectAction($path, [], Request::create("https://{$host}/{$path}")))()?->getTargetUrl();
}

it('only redirects a request to the redirects of the scope of its host', function () {
    scopedRedirect(['from' => 'old', 'to' => 'main-new']);
    scopedRedirect(['from' => 'old', 'to' => 'careers-new', 'scope' => 'careers']);
    scopedRedirect(['from' => 'main-', 'to' => 'replaced-', 'type' => Type::Replace]);
    scopedRedirect(['from' => 'careers-', 'to' => 'replaced-', 'type' => Type::Replace, 'scope' => 'careers']);

    expect(redirectOn('main.test', 'old'))->toEndWith('/main-new')
        ->and(redirectOn('careers.test', 'old'))->toEndWith('/careers-new')
        ->and(redirectOn('main.test', 'main-page'))->toEndWith('/replaced-page')
        ->and(redirectOn('main.test', 'careers-page'))->toBeNull()
        ->and(redirectOn('careers.test', 'careers-page'))->toEndWith('/replaced-page')
        ->and(redirectOn('careers.test', 'main-page'))->toBeNull();
});

it('only turns scopes on with a resolver', function () {
    expect(RedirectHelper::scopesEnabled())->toBeTrue()
        ->and(RedirectHelper::currentScope(Request::create('https://careers.test')))->toBe('careers');

    RedirectHelper::resolveScopeUsing(null);

    expect(RedirectHelper::scopesEnabled())->toBeFalse()
        ->and(RedirectHelper::currentScope(Request::create('https://careers.test')))->toBeNull();
});

it('only lists and exports the redirects of the scope of the panel', function () {
    scopedRedirect(['from' => 'main', 'to' => 'new']);
    scopedRedirect(['from' => 'careers', 'to' => 'new', 'scope' => 'careers']);

    app()->register(LivewireServiceProvider::class);
    app()->register(FilamentServiceProvider::class);
    app()->instance('request', Request::create('https://careers.test/admin/redirects'));

    expect(RedirectResource::getEloquentQuery()->pluck('from')->all())->toBe(['careers']);
});

it('caches the pattern redirects of each scope under its own key', function () {
    config()->set('filament-redirects.cache.enabled', true);
    scopedRedirect(['from' => 'main-', 'to' => 'replaced-', 'type' => Type::Replace]);
    scopedRedirect(['from' => 'careers-', 'to' => 'replaced-', 'type' => Type::Replace, 'scope' => 'careers']);

    redirectOn('main.test', 'anything');
    redirectOn('careers.test', 'anything');

    expect(Cache::get(Keys::cacheFor(null))->pluck('from')->all())->toBe(['main-'])
        ->and(Cache::get(Keys::cacheFor('careers'))->pluck('from')->all())->toBe(['careers-'])
        ->and(Keys::cacheFor(null))->toBe(Keys::Cache->value);
});

it('clears the cache of the scope a redirect moves away from and to', function () {
    $redirect = scopedRedirect(['from' => 'old', 'to' => 'new']);
    Cache::put(Keys::cacheFor(null), 'main');
    Cache::put(Keys::cacheFor('careers'), 'careers');

    $redirect->update(['scope' => 'careers']);

    expect(Cache::has(Keys::cacheFor(null)))->toBeFalse()
        ->and(Cache::has(Keys::cacheFor('careers')))->toBeFalse();
});

it('only clears the cache of the scope of the redirect', function () {
    $redirect = scopedRedirect(['from' => 'old', 'to' => 'new', 'scope' => 'careers']);
    Cache::put(Keys::cacheFor(null), 'main');

    $redirect->update(['to' => 'other']);

    expect(Cache::has(Keys::cacheFor(null)))->toBeTrue();
});

it('imports into the scope passed as an option', function () {
    $columnMap = collect(RedirectImporter::getColumns())
        ->mapWithKeys(fn ($column) => [$column->getName() => $column->getName()])
        ->all();

    (new RedirectImporter(new Import(), $columnMap, ['scope' => 'careers']))([
        'from' => 'old-page',
        'to' => 'new-page',
        'type' => 'static',
        'status_code' => '301',
        'include_headers' => false,
        'include_query' => false,
        'category' => null,
        'title' => null,
    ]);

    expect(Redirect::where('from', 'old-page')->value('scope'))->toBe('careers');
});

it('only follows the redirects of its scope to find a circular redirect', function (?string $scope, bool $fails) {
    scopedRedirect(['from' => 'b', 'to' => 'a', 'scope' => 'careers']);

    $failed = false;
    (new NoCircularRedirect('a', $scope))->validate('to', 'b', function () use (&$failed) {
        $failed = true;
    });

    expect($failed)->toBe($fails);
})->with([
    'the same scope' => ['careers', true],
    'another scope' => [null, false],
]);

it('takes the base URL of the current scope from the request', function () {
    app()->instance('request', Request::create('https://careers.test/admin/redirects'));

    expect(RedirectHelper::url('old', scope: 'careers'))->toBe('https://careers.test/old')
        ->and(RedirectHelper::url('old', scope: 'other'))->toBe('https://main.test/old')
        ->and(RedirectHelper::url('old'))->toBe('https://main.test/old');
});

it('prefers the base URL resolver over the request', function () {
    app()->instance('request', Request::create('https://careers.test/admin/redirects'));
    RedirectHelper::baseUrlUsing(fn (string $scope): ?string => $scope === 'careers' ? 'https://www.careers.test/' : null);

    expect(RedirectHelper::url('old', scope: 'careers'))->toBe('https://www.careers.test/old');
});

it('only checks a relative destination of a scope with a base URL resolver', function () {
    config()->set('filament-redirects.checks.base_url', 'http://localhost');
    app()->instance('request', Request::create('https://careers.test/admin/redirects'));
    $careers = scopedRedirect(['from' => 'old', 'to' => 'new', 'scope' => 'careers']);

    expect($careers->checkableDestination())->toBeNull()
        ->and(scopedRedirect(['from' => 'old', 'to' => 'https://example.com', 'scope' => 'careers'])->checkableDestination())->toBe('https://example.com')
        ->and(scopedRedirect(['from' => 'old', 'to' => 'new'])->checkableDestination())->toBe('http://localhost/new');

    RedirectHelper::baseUrlUsing(fn (string $scope): string => 'https://careers.test');

    expect($careers->checkableDestination())->toBe('https://careers.test/new');
});

it('works without the scope column when scopes are off', function () {
    RedirectHelper::resolveScopeUsing(null);
    config()->set('filament-redirects.cache.enabled', true);
    (require __DIR__ . '/../../database/migrations/2026_12_17_000000_add_scope_to_redirects_table.php')->down();

    $redirect = scopedRedirect(['from' => 'old', 'to' => 'new']);
    scopedRedirect(['from' => 'main-', 'to' => 'replaced-', 'type' => Type::Replace]);
    $redirect->update(['to' => 'other']);

    $columnMap = collect(RedirectImporter::getColumns())
        ->mapWithKeys(fn ($column) => [$column->getName() => $column->getName()])
        ->all();
    (new RedirectImporter(new Import(), $columnMap, ['scope' => null]))([
        'from' => 'imported',
        'to' => 'new-page',
        'type' => 'static',
        'status_code' => '301',
        'include_headers' => false,
        'include_query' => false,
        'category' => null,
        'title' => null,
    ]);

    expect(redirectOn('careers.test', 'old'))->toEndWith('/other')
        ->and(redirectOn('careers.test', 'main-page'))->toEndWith('/replaced-page')
        ->and(redirectOn('main.test', 'imported'))->toEndWith('/new-page');
});

it('never reads the missing scope column when scopes are off', function () {
    RedirectHelper::resolveScopeUsing(null);
    (require __DIR__ . '/../../database/migrations/2026_12_17_000000_add_scope_to_redirects_table.php')->down();
    Model::shouldBeStrict();
    scopedRedirect(['from' => 'old', 'to' => 'new']);

    // a new model may miss an attribute, only one from the database throws
    Redirect::sole()->update(['to' => 'other']);

    expect(Redirect::sole()->checkableDestination())->toBe('https://main.test/other')
        ->and(Redirect::sole()->delete())->toBeTrue();
});

it('ignores the scope of a redirect when scopes are off', function () {
    RedirectHelper::resolveScopeUsing(null);
    $redirect = scopedRedirect(['from' => 'old', 'to' => 'new', 'scope' => 'careers']);
    Cache::put(Keys::cacheFor(null), 'every redirect');

    $redirect->update(['to' => 'other']);

    expect(Cache::has(Keys::cacheFor(null)))->toBeFalse()
        ->and($redirect->checkableDestination())->toBe('https://main.test/other');
});
