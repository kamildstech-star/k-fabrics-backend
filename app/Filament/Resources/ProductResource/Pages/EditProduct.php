<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\Product;
use App\Services\CatalogPublication;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['status']);

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('checkReadiness')
                ->label('Check readiness')
                ->icon('heroicon-o-clipboard-document-check')
                ->modalHeading('Publication readiness')
                ->modalDescription(function (): string {
                    $issues = app(CatalogPublication::class)->issues($this->getRecord());

                    return $issues === []
                        ? 'The saved product is ready to publish.'
                        : 'Before publishing: '.implode(' ', $issues);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),
            Actions\Action::make('publish')
                ->visible(fn () => $this->getRecord()->status !== 'active')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Publish the saved product after checking the category, price, primary image and available variants. Unsaved edits are not published.')
                ->action(function (Product $record): void {
                    try {
                        app(CatalogPublication::class)->publish($record);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Product is not ready')->body(implode(' ', $exception->errors()['readiness']))->danger()->persistent()->send();

                        return;
                    }

                    $record->refresh();
                    $this->refreshFormData(['status_display']);
                    Notification::make()->title('Product published')->success()->send();
                }),
            Actions\Action::make('archive')
                ->visible(fn () => $this->getRecord()->status !== 'archived')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('Remove this product from the storefront. Its variants, stock and order history will be kept.')
                ->action(function (Product $record): void {
                    app(CatalogPublication::class)->archive($record);
                    $record->refresh();
                    $this->refreshFormData(['status_display', 'is_featured']);
                    Notification::make()->title('Product archived')->success()->send();
                }),
        ];
    }
}
