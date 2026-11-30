<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ShipmentEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'shipmentEvents';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->canManagePayments() === true && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('created_at')->label('Recorded at')->dateTime(),
            Tables\Columns\TextColumn::make('event')->badge()->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->headline()),
            Tables\Columns\TextColumn::make('operator.name')->label('Recorded by')->placeholder('System or former staff'),
            Tables\Columns\TextColumn::make('details.to')->label('New status')->placeholder('—'),
            Tables\Columns\TextColumn::make('details.note')->label('Reason / inspection note')->wrap()->placeholder('—'),
        ])->defaultSort('id', 'desc');
    }
}
