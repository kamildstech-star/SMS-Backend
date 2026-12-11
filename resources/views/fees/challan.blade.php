@extends('fees.layout')

@section('title', 'Fee challan')
@section('label', 'Fee challan')
@section('reference')
    Challan {{ $record->invoice_no }}
@endsection

@section('body')
    <dl>
        <dt>Student</dt><dd>{{ $record->student_name }} ({{ $record->admission_no }})</dd>
        <dt>Class / section</dt><dd>{{ $record->class_name }} / {{ $record->section_name }}</dd>
        <dt>Billing month</dt><dd>{{ $record->month }}</dd>
        <dt>Due date</dt><dd>{{ $record->due_on }}</dd>
    </dl>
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
    <table class="totals">
        <caption class="label">Current balance</caption>
        <tbody>
            <tr><th scope="row">Base charges</th><td>{{ $money($record->base_paisa) }}</td></tr>
            <tr><th scope="row">Concession</th><td>{{ $money(-((int) $record->discount_paisa)) }}</td></tr>
            <tr><th scope="row">Issued total</th><td>{{ $money($record->issued_paisa) }}</td></tr>
            <tr><th scope="row">Posted adjustments and late fees</th><td>{{ $money($record->adjustments_paisa) }}</td></tr>
            <tr><th scope="row">Net paid</th><td>{{ $money($record->net_paid_paisa) }}</td></tr>
        </tbody>
        <tfoot><tr><th scope="row">Balance due</th><td>{{ $money($record->balance_paisa) }}</td></tr></tfoot>
    </table>
@endsection

@section('note')
    This challan is not a payment receipt.
@endsection
