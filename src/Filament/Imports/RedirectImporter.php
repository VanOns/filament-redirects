<?php

namespace VanOns\FilamentRedirects\Filament\Imports;

use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use VanOns\FilamentRedirects\Enums\Type;
use VanOns\FilamentRedirects\Helpers\RedirectHelper;
use VanOns\FilamentRedirects\Models\Redirect;
use VanOns\FilamentRedirects\Rules\NoCircularRedirect;
use VanOns\FilamentRedirects\Rules\NotSelfRedirect;
use VanOns\FilamentRedirects\Rules\ValidGroupReferences;
use VanOns\FilamentRedirects\Rules\ValidRegex;

class RedirectImporter extends Importer
{
    protected static ?string $model = Redirect::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('from')
                ->label(__('filament-redirects::general.from'))
                ->castStateUsing(fn (?string $state) => empty($state) ? null : trim($state, '/'))
                ->rules(['required', 'string', 'max:255']),
            ImportColumn::make('to')
                ->label(__('filament-redirects::general.to'))
                ->castStateUsing(fn (string $state) => empty($state) ? null : trim($state, '/'))
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('type')
                ->label(__('filament-redirects::general.type'))
                ->rules(['required', 'string', 'in:static,match,replace']),
            ImportColumn::make('status_code')
                ->label(__('filament-redirects::general.status_code'))
                ->rules(['required', 'integer', 'in:301,302,303,307,308']),
            ImportColumn::make('include_headers')
                ->label(__('filament-redirects::general.include_headers'))
                ->rules(['required', 'boolean']),
            ImportColumn::make('include_query')
                ->label(__('filament-redirects::general.include_query'))
                ->rules(['required', 'boolean']),
            ImportColumn::make('category')
                ->label(__('filament-redirects::general.category'))
                ->castStateUsing(fn (?string $state) => empty($state) ? null : trim($state))
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('title')
                ->label(__('filament-redirects::general.title'))
                ->castStateUsing(fn (?string $state) => empty($state) ? null : trim($state))
                ->rules(['nullable', 'string', 'max:255']),
        ];
    }

    public function beforeSave(): void
    {
        $from = $this->data['from'] ?? null;
        $rules = ['to' => [new NotSelfRedirect($from), new NoCircularRedirect($from, $this->scope())]];

        if (($this->data['type'] ?? null) === Type::Match->value) {
            $rules['from'] = [new ValidRegex()];
            $rules['to'][] = new ValidGroupReferences($from);
        }

        $validator = validator(
            ['from' => $from, 'to' => $this->data['to'] ?? null],
            $rules,
        );

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
    }

    public function resolveRecord(): Redirect
    {
        return RedirectHelper::scopesEnabled() ? new Redirect(['scope' => $this->scope()]) : new Redirect();
    }

    /**
     * The import runs on the queue, so ListRedirects passes the panel's scope as an option.
     */
    private function scope(): ?string
    {
        $scope = $this->options['scope'] ?? null;

        return is_string($scope) ? $scope : null;
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = __('filament-redirects::general.import_success', ['successful_rows' => Number::format($import->successful_rows)]);

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= __('filament-redirects::general.rows_failed', ['failed_rows' => Number::format($failedRowsCount)]);
        }

        return $body;
    }
}
