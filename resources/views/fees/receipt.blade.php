@extends('fees.layout')

@section('title', 'Fee receipt')
@section('label', 'Fee receipt')
@section('reference')
    Receipt {{ $record->receipt_no }}
@endsection

@section('body')
    <dl>
        <dt>Student</dt><dd>{{ $record->student_name }} ({{ $record->admission_no }})</dd>
        <dt>Recorded date</dt><dd>{{ $record->business_date }}</dd>
        <dt>Method</dt><dd>{{ $record->method === 'bank' ? 'Verified bank payment' : 'Cash' }}</dd>
    </dl>
    <table>
        <caption class="label">Original allocations</caption>
        <thead><tr><th scope="col">Invoice</th><th scope="col">Amount</th></tr></thead>
        <tbody>
        @foreach ($items as $item)
            <tr><td>{{ $item->label }} ({{ $item->month }})</td><td>{{ $money($item->amount_paisa) }}</td></tr>
        @endforeach
        </tbody>
        <tfoot><tr><th scope="row">Original amount received</th><td>{{ $money($record->amount_paisa) }}</td></tr></tfoot>
    </table>
    @if ($refunded || $corrected)
        <table class="totals">
            <caption class="label">Subsequent changes on record</caption>
            <tbody>
                @foreach ($changes as $change)
                    <tr><th scope="row">{{ $change->kind === 'refund' ? 'Refund' : 'Correction' }}:
                        {{ $change->invoice_no }} ({{ $change->month }})</th><td>{{ $money($change->amount_paisa) }}</td></tr>
                @endforeach
                <tr><th scope="row">Total refunds recorded</th><td>{{ $money($refunded) }}</td></tr>
                <tr><th scope="row">Total corrections recorded</th><td>{{ $money($corrected) }}</td></tr>
            </tbody>
            <tfoot><tr><th scope="row">Remaining from this payment</th><td>{{ $money((int) $record->amount_paisa - $refunded - $corrected) }}</td></tr></tfoot>
        </table>
    @endif
@endsection

@section('note')
    Reprints retain the original receipt number and amount. Any later recorded changes are shown separately.
@endsection
