<?php

namespace App\Filament\Resources\ProductResource\RelationManagers;

use App\Models\ProductImage;
use App\Services\CatalogImages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class ImagesRelationManager extends RelationManager
{
    protected static string $relationship = 'images';

    protected static ?string $recordTitleAttribute = 'alt_text';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('image_url')
                    ->label('Image URL')
                    ->required()
                    ->url()
                    ->placeholder('https://images.unsplash.com/...')
                    ->maxLength(500)
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('alt_text')
                    ->label('Alt Text')
                    ->placeholder('e.g. Ivory Suit Front Angle')
                    ->maxLength(255),
                Forms\Components\TextInput::make('sort_order')
                    ->label('Display Order')
                    ->integer()
                    ->minValue(0)
                    ->default(0),
                Forms\Components\Placeholder::make('primary_help')
                    ->label('Primary photo')
                    ->content('Save the image, then use Make primary to choose it as the cover. Add a new photo before replacing a live cover.'),
            ])->columns(2);
    }

    private function savePhoto(array $data, ?ProductImage $record = null): ProductImage
    {
        $formPath = $this->getMountedTableActionForm()->getStatePath();
        try {
            return app(CatalogImages::class)->save($this->getOwnerRecord(), $data, $record);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $errors, string $field): array => ["{$formPath}.{$field}" => $errors])->all());
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->reorderable('sort_order')
            ->defaultSort('sort_order', 'asc')
            ->columns([
                Tables\Columns\ImageColumn::make('image_url')
                    ->label('Preview')
                    ->square(),
                Tables\Columns\TextColumn::make('image_url')
                    ->label('URL')
                    ->limit(40)
                    ->color('gray'),
                Tables\Columns\TextColumn::make('alt_text')->searchable(),
                Tables\Columns\IconColumn::make('is_primary')->label('Primary')->boolean(),
                Tables\Columns\TextColumn::make('sort_order')->label('Order')->sortable(),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->using(fn (array $data): ProductImage => $this->savePhoto($data)),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->using(fn (ProductImage $record, array $data): ProductImage => $this->savePhoto($data, $record)),
                Tables\Actions\Action::make('makePrimary')
                    ->label('Make primary')
                    ->icon('heroicon-o-photo')
                    ->requiresConfirmation()
                    ->modalDescription('Use this photo as the cover. Other photos, including the former cover, remain in the gallery.')
                    ->action(function (ProductImage $record): void {
                        try {
                            app(CatalogImages::class)->makePrimary($this->getOwnerRecord(), $record);
                        } catch (ValidationException $exception) {
                            $this->notifyRejected($exception);

                            return;
                        }

                        Notification::make()->title('Primary photo updated')->success()->send();
                    }),
                Tables\Actions\Action::make('delete')
                    ->color('danger')
                    ->label('Remove photo')
                    ->icon('heroicon-o-trash')
                    ->requiresConfirmation()
                    ->modalDescription('A live primary photo must be replaced before it can be removed.')
                    ->action(function (ProductImage $record): void {
                        try {
                            app(CatalogImages::class)->remove($this->getOwnerRecord(), $record);
                        } catch (ValidationException $exception) {
                            $this->notifyRejected($exception);

                            return;
                        }

                        Notification::make()->title('Photo removed')->success()->send();
                    }),
            ]);
    }

    private function notifyRejected(ValidationException $exception): void
    {
        Notification::make()->title('Photo not changed')
            ->body(implode(' ', $exception->validator->errors()->all()))->danger()->send();
    }
}
