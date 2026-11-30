<?php

namespace App\Filament\Resources\ProductResource\RelationManagers;

use App\Models\ProductVariant;
use App\Services\CatalogStock;
use App\Services\CatalogVariants;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class VariantsRelationManager extends RelationManager
{
    protected static string $relationship = 'variants';

    protected static ?string $recordTitleAttribute = 'sku';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('sku')
                    ->label('SKU')
                    ->required()
                    ->unique(ProductVariant::class, 'sku', ignoreRecord: true)
                    ->maxLength(255),
                Forms\Components\Select::make('size')
                    ->options([
                        'XS' => 'Extra Small (XS)',
                        'S' => 'Small (S)',
                        'M' => 'Medium (M)',
                        'L' => 'Large (L)',
                        'XL' => 'Extra Large (XL)',
                        'XXL' => 'Double Extra Large (XXL)',
                        'Custom' => 'Custom Fit',
                    ])
                    ->required(),
                Forms\Components\TextInput::make('color')
                    ->placeholder('e.g. Ivory, Sage Green')
                    ->maxLength(50),
                Forms\Components\ColorPicker::make('color_hex')
                    ->label('Color Swatch'),
                Forms\Components\TextInput::make('price_override')
                    ->label('Price Override (PKR)')
                    ->numeric()
                    ->minValue(0.01)
                    ->maxValue(99_999_999.99)
                    ->step(0.01)
                    ->prefix('Rs.')
                    ->placeholder('Leave blank to use base price'),
                Forms\Components\Placeholder::make('stock_help')
                    ->label('Stock quantity')
                    ->content('Manage opening stock and stock changes through Adjust stock after saving this variant.'),
                Forms\Components\Toggle::make('is_active')
                    ->label('Available for Purchase')
                    ->default(true),
            ])->columns(2);
    }

    private function saveVariant(array $data, ?ProductVariant $record = null): ProductVariant
    {
        $formPath = $this->getMountedTableActionForm()->getStatePath();

        try {
            return app(CatalogVariants::class)->save($this->getOwnerRecord(), $data, $record);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $errors, string $field): array => ["{$formPath}.{$field}" => $errors])->all());
        } catch (QueryException $exception) {
            $driverMessage = (string) ($exception->errorInfo[2] ?? '');
            if (str_contains($driverMessage, 'product_variants_sku_unique') || str_contains($driverMessage, 'product_variants.sku')) {
                throw ValidationException::withMessages(["{$formPath}.sku" => 'This SKU is already in use.']);
            }

            throw $exception;
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('size')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Custom' => 'warning',
                        default => 'primary',
                    }),
                Tables\Columns\TextColumn::make('color')
                    ->searchable(),
                Tables\Columns\ColorColumn::make('color_hex')
                    ->label('Swatch'),
                Tables\Columns\TextColumn::make('price_override')
                    ->label('Price Override')
                    ->money('PKR')
                    ->placeholder('Default'),
                Tables\Columns\TextColumn::make('stock_quantity')
                    ->label('Stock')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color(fn (int $state): string => match (true) {
                        $state <= 0 => 'danger',
                        $state < 10 => 'warning',
                        default => 'success',
                    }),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('size')
                    ->options([
                        'XS' => 'XS',
                        'S' => 'S',
                        'M' => 'M',
                        'L' => 'L',
                        'XL' => 'XL',
                        'XXL' => 'XXL',
                        'Custom' => 'Custom',
                    ]),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->using(fn (array $data): ProductVariant => $this->saveVariant($data)),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->using(fn (ProductVariant $record, array $data): ProductVariant => $this->saveVariant($data, $record)),
                Tables\Actions\Action::make('adjustStock')
                    ->label('Adjust stock')
                    ->icon('heroicon-o-arrows-up-down')
                    ->visible(fn (ProductVariant $record) => $record->size !== 'Custom')
                    ->modalDescription('Use a positive or negative change, not the final stock. Each adjustment is recorded with your name and reason.')
                    ->form([
                        Forms\Components\TextInput::make('quantity_change')->label('Quantity change')
                            ->required()->integer()->minValue(-1_000_000)->maxValue(1_000_000),
                        Forms\Components\Textarea::make('reason')->required()->minLength(5)->maxLength(255),
                    ])
                    ->action(function (ProductVariant $record, array $data): void {
                        try {
                            app(CatalogStock::class)->adjust($record, (int) $data['quantity_change'], $data['reason'], Auth::guard('web')->user());
                        } catch (ValidationException $exception) {
                            Notification::make()->title('Stock not changed')->body(implode(' ', $exception->validator->errors()->all()))->danger()->send();

                            return;
                        }

                        Notification::make()->title('Stock adjustment recorded')->success()->send();
                    }),
                Tables\Actions\Action::make('stockHistory')
                    ->label('Stock history')
                    ->icon('heroicon-o-clock')
                    ->modalHeading(fn (ProductVariant $record): string => "Staff stock adjustments for {$record->sku}")
                    ->modalContent(fn (ProductVariant $record) => view('admin.catalog.stock-history', [
                        'entries' => $record->stockAdjustments()->latest('id')->limit(25)->get(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }
}
