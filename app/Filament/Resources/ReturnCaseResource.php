<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ReturnCaseResource\Pages\ListReturnCases;
use App\Models\ReturnCase;
use App\Models\ReturnCaseLine;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class ReturnCaseResource extends Resource
{
    protected static ?string $model = ReturnCase::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?string $navigationGroup = 'Orders & Fulfillment';

    protected static ?string $navigationLabel = 'Returns & Exchanges';

    public static function canViewAny(): bool
    {
        return Auth::user()?->canManagePayments() === true;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('lines.item'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('reference')->label('Request reference')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('order.order_number')->label('Order')->searchable()
                    ->url(fn (ReturnCase $record): string => OrderResource::getUrl('edit', ['record' => $record->order_id])),
                Tables\Columns\TextColumn::make('type')->formatStateUsing(fn (string $state): string => ReturnCase::TYPES[$state] ?? $state),
                Tables\Columns\TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => ReturnCase::STATUSES[$state] ?? $state),
                Tables\Columns\TextColumn::make('created_at')->label('Submitted')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('handler.name')->label('Last handled by')->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(ReturnCase::STATUSES),
                Tables\Filters\SelectFilter::make('type')->options(ReturnCase::TYPES),
            ])
            ->actions([
                Tables\Actions\Action::make('readRequest')
                    ->label('View request')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->infolist(fn (Infolist $infolist): Infolist => $infolist->schema([
                        TextEntry::make('reason')->formatStateUsing(fn (string $state): string => ReturnCase::REASONS[$state] ?? $state),
                        TextEntry::make('description')->label('Customer description')->columnSpanFull(),
                        TextEntry::make('affected')->label('Affected items')->columnSpanFull()->listWithLineBreaks()
                            ->state(fn (ReturnCase $record): array => $record->lines->map(fn (ReturnCaseLine $line): string => self::lineLabel($line)
                                ." · requested {$line->requested_quantity}, received {$line->received_quantity}, restocked {$line->restocked_quantity}")->all())
                            ->placeholder('Legacy or service-only request; see customer notes.'),
                        TextEntry::make('resolution')->label('Resolution')->formatStateUsing(fn (string $state): string => ReturnCase::RESOLUTIONS[$state] ?? $state),
                        TextEntry::make('refund_authorized_minor')->label('Authorized refund (PKR)')
                            ->formatStateUsing(fn (int $state): string => \App\Services\Money::decimal($state))
                            ->visible(fn (ReturnCase $record): bool => $record->resolution === 'refund'),
                        TextEntry::make('resolution_reference')->label('Replacement dispatch reference')->placeholder('—'),
                        TextEntry::make('staff_note')->label('Latest internal staff note')->placeholder('No note')->columnSpanFull(),
                    ])),
                Tables\Actions\Action::make('advance')
                    ->label('Update status')
                    ->visible(fn (ReturnCase $record): bool => $record->nextOptions() !== [])
                    ->modalDescription('Record only what has happened. This does not move money or send a replacement. At inspection, enter only verified sellable units to add them back into stock.')
                    ->form(fn (ReturnCase $record): array => self::workflowFields($record))
                    ->action(function (ReturnCase $record, array $data): void {
                        $staff = Auth::user();
                        abort_unless($staff instanceof User, 403);
                        $record->advance($data['status'], $staff, $data['staff_note'] ?? null, $data);
                    }),
            ]);
    }

    private static function workflowFields(ReturnCase $record): array
    {
        $isReceiving = $record->status === 'approved';
        $isInspecting = $record->status === 'received';
        return [
            Forms\Components\Select::make('status')->options($record->nextOptions())->required()
                ->default(count($record->nextOptions()) === 1 ? array_key_first($record->nextOptions()) : null),
            ...($isReceiving || $isInspecting ? $record->lines->map(function (ReturnCaseLine $line) use ($isReceiving): Forms\Components\TextInput {
                return Forms\Components\TextInput::make("quantities.{$line->id}")
                    ->label(($isReceiving ? 'Received: ' : 'Sellable and approved to restock: ').self::lineLabel($line))
                    ->default(0)->integer()->minValue(0)
                    ->maxValue($isReceiving ? $line->requested_quantity : $line->received_quantity)->required();
            })->all() : []),
            ...($isReceiving ? [
                Forms\Components\Checkbox::make('no_physical_return')
                    ->label('No physical return needed (record why in the private note)'),
            ] : []),
            ...($isInspecting ? [
                Forms\Components\Select::make('resolution')->options(ReturnCase::RESOLUTIONS)->required()->live(),
                Forms\Components\TextInput::make('refund_amount')->label('Authorized refund (PKR)')
                    ->numeric()->minValue(0.01)->maxValue(99999999.99)
                    ->visible(fn (Get $get): bool => $get('resolution') === 'refund')->required(),
            ] : []),
            ...($record->status === 'inspected' && $record->resolution === 'exchange' ? [
                Forms\Components\TextInput::make('resolution_reference')->label('Actual replacement dispatch reference')->maxLength(120)->required(),
            ] : []),
            Forms\Components\Textarea::make('staff_note')->label('Private staff note')->maxLength(1000)->rows(3)->required($isInspecting),
        ];
    }

    private static function lineLabel(ReturnCaseLine $line): string
    {
        return implode(' / ', array_filter([$line->item->product_name, $line->item->size, $line->item->color]));
    }

    public static function getPages(): array
    {
        return ['index' => ListReturnCases::route('/')];
    }
}
