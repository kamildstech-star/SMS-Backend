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
    @include('fees.charges')
    <table class="totals">
        <caption class="label">Current balance</caption>
        <tbody>
            <tr><th scope="row">Base charges</th><td>{{ $money($record->base_paisa) }}</td></tr>
            <tr><th scope="row">Concession</th><td>{{ $money(-((int) $record->discount_paisa)) }}</td></tr>
            <tr><th scope="row">Issued total</th><td>{{ $money($record->issued_paisa) }}</td></tr>
            <tr><th scope="row">Posted adjustments and late fees</th><td>{{ $money($record->adjustments_paisa) }}</td></tr>
            <tr><th scope="row">Net paid</th><td>{{ $money($record->net_paid_paisa) }}</td></tr>
        </tbody>
        <tfoot><tr><th scope="row">Balance on this challan</th><td>{{ $money($record->balance_paisa) }}</td></tr></tfoot>
    </table>
    @if ($earlier_count > 0)
        <table class="totals">
            <caption class="label">Balance including earlier invoices</caption>
            <tbody><tr><th scope="row">Earlier unpaid invoices ({{ $earlier_count }})</th>
                <td>{{ $money($earlier_balance_paisa) }}</td></tr></tbody>
            <tfoot><tr><th scope="row">Total including earlier unpaid invoices</th>
                <td>{{ $money((int) $record->balance_paisa + $earlier_balance_paisa) }}</td></tr></tfoot>
        </table>
        <p class="muted">Earlier invoices are shown separately, not charged again. Allocate payments to their original invoice references.</p>
    @endif
@endsection

@section('note')
    This challan is not a payment receipt.
@endsection
