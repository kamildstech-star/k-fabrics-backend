<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Resources\OrderResource;
use App\Services\OrderLifecycle;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(OrderLifecycle::class)->updateDetails($record, $data, auth()->user());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('printTailorSheet')
                ->label('Print Tailor Sheet')
                ->icon('heroicon-o-printer')
                ->visible(fn (): bool => auth()->user()?->canManagePayments() === true)
                ->url(fn () => route('admin.orders.tailor-sheet', ['order' => $this->record]))
                ->openUrlInNewTab(),
            Actions\Action::make('confirmOrder')
                ->label('Confirm order')
                ->visible(fn (): bool => $this->record->order_status === 'pending')
                ->requiresConfirmation()
                ->modalDescription('For COD, verify with the customer first. If their stock hold has expired, they will need to place a new order.')
                ->action(fn () => $this->perform(fn () => app(OrderLifecycle::class)->confirm(
                    $this->record, $this->record->payment_method === 'cod' ? 'manual_call' : 'advance_paid', auth()->user()
                ))),
            Actions\Action::make('recordPayment')
                ->label('Record verified payment / refund')
                ->visible(fn (): bool => auth()->user()?->canManagePayments() === true)
                ->modalDescription('Only record money that actually moved. For COD, match the courier statement to the delivered consignment and enter a unique payment reference for this entry.')
                ->form([
                    Forms\Components\Select::make('kind')->options(['receipt' => 'Payment received', 'refund' => 'Refund issued'])->required()->live(),
                    Forms\Components\TextInput::make('courier_batch_reference')->label('Courier statement / batch reference')
                        ->maxLength(120)
                        ->visible(fn (Forms\Get $get): bool => $this->record->payment_method === 'cod' && $get('kind') === 'receipt')
                        ->required(fn (Forms\Get $get): bool => $this->record->payment_method === 'cod' && $get('kind') === 'receipt'),
                    Forms\Components\TextInput::make('amount')->label('Amount (PKR)')->prefix('Rs.')->numeric()->minValue(0.01)->maxValue(99999999.99)->required(),
                    Forms\Components\TextInput::make('reference')->maxLength(120)->required(),
                    Forms\Components\DateTimePicker::make('received_at')->label('Transaction time')->default(now())->maxDate(now())->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(auth()->user()?->canManagePayments(), 403);
                    $this->perform(fn () => app(OrderLifecycle::class)->recordPayment(
                        $this->record, $data['kind'], (string) $data['amount'], $data['reference'], Carbon::parse($data['received_at']),
                        auth()->user(), $data['courier_batch_reference'] ?? null
                    ));
                }),
            Actions\Action::make('advanceOrder')
                ->label('Update fulfillment')
                ->modalDescription(fn (): ?string => $this->record->order_status === 'packed'
                    ? 'Save the courier name and consignment ID on this order before marking it dispatched.' : null)
                ->visible(fn (): bool => $this->record->rto_state === null
                    && in_array($this->record->order_status, ['confirmed', 'stitching', 'packed', 'shipped'], true))
                ->form([
                    Forms\Components\Select::make('status')->options(fn () => match ($this->record->order_status) {
                        'confirmed', 'stitching' => ['packed' => 'Packed'],
                        'packed' => ['shipped' => 'Dispatched'],
                        'shipped' => ['delivered' => 'Delivered'],
                        default => [],
                    })->required(),
                ])
                ->action(fn (array $data) => $this->perform(fn () => app(OrderLifecycle::class)->advanceOrder($this->record, $data['status'], auth()->user()))),
            $this->courierReturnAction('in_transit', null, 'Start courier return'),
            $this->courierReturnAction('received', 'in_transit', 'Receive returned parcel'),
            $this->courierReturnAction('inspected', 'received', 'Inspect returned parcel'),
            Actions\Action::make('cancelOrder')
                ->label('Cancel order')
                ->color('danger')
                ->visible(fn (): bool => auth()->user()?->canManagePayments() === true
                    && in_array($this->record->order_status, ['pending', 'confirmed', 'packed'], true))
                ->form([Forms\Components\Textarea::make('reason')->maxLength(255)->required()])
                ->action(function (array $data): void {
                    abort_unless(auth()->user()?->canManagePayments(), 403);
                    $this->perform(fn () => app(OrderLifecycle::class)->cancel($this->record, $data['reason'], 'staff', auth()->user()));
                }),
        ];
    }

    private function courierReturnAction(string $state, ?string $expected, string $label): Actions\Action
    {
        return Actions\Action::make('courierReturn'.$state)
            ->label($label)
            ->visible(fn (): bool => $this->record->order_status === 'shipped' && $this->record->rto_state === $expected
                && ($state !== 'inspected' || auth()->user()?->canManagePayments() === true))
            ->modalDescription($state === 'inspected'
                ? 'Count only physically received, sellable items. Leave damaged or missing items at zero; this stock update cannot be repeated.'
                : 'Use for an undelivered parcel returning from the courier, not a customer return after delivery.')
            ->form(function () use ($state): array {
                $fields = [Forms\Components\Textarea::make('note')->label('Private reason or inspection note')->required()->maxLength(255)];
                if ($state !== 'inspected') {
                    return $fields;
                }
                foreach ($this->record->items()->with('variant')->get() as $line) {
                    $maximum = min($line->quantity, $line->reserved_quantity ?? $line->quantity);
                    if ($maximum > 0 && $line->size !== 'Custom' && $line->variant && $line->variant->size !== 'Custom') {
                        $fields[] = Forms\Components\TextInput::make('restock.'.$line->id)
                            ->label($line->product_name.' / '.$line->size.' / '.$line->color.' (max '.$maximum.')')
                            ->integer()->minValue(0)->maxValue($maximum)->default(0)->required();
                    }
                }

                return $fields;
            })
            ->action(fn (array $data) => $this->perform(fn () => app(OrderLifecycle::class)->updateCourierReturn(
                $this->record, $state, $data['restock'] ?? [], $data['note'], auth()->user()
            )));
    }

    private function perform(callable $action): void
    {
        try {
            $action();
            Notification::make()->title('Order updated')->success()->send();
        } catch (ValidationException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
        $this->record->refresh();
        $this->refreshFormData(['order_status', 'payment_status', 'confirmation_channel', 'confirmed_at', 'cancelled_reason', 'rto_state']);
    }
}
