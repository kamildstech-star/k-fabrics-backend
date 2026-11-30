<p class="text-sm">Most recent 25 manual adjustments. Checkout reservations and releases are recorded through orders.</p>
<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead>
            <tr><th scope="col">Date</th><th scope="col">Staff</th><th scope="col">Change</th><th scope="col">Stock</th><th scope="col">Reason</th></tr>
        </thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr>
                    <td>{{ $entry->created_at->format('Y-m-d H:i') }}</td>
                    <td>{{ $entry->staff_name }}</td>
                    <td>{{ $entry->quantity_change > 0 ? '+' : '' }}{{ $entry->quantity_change }}</td>
                    <td>{{ $entry->quantity_before }} → {{ $entry->quantity_after }}</td>
                    <td>{{ $entry->reason }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No manual stock adjustments recorded.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
