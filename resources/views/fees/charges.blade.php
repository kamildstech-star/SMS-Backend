<table>
    <caption class="label">Invoice items as issued</caption>
    <thead><tr><th scope="col">Fee</th><th scope="col">Amount</th></tr></thead>
    <tbody>
    @forelse ($items as $item)
        <tr><td>{{ $item->label }}</td><td>{{ $money($item->amount_paisa) }}</td></tr>
    @empty
        <tr><td colspan="2">No item lines are available.</td></tr>
    @endforelse
    </tbody>
</table>
