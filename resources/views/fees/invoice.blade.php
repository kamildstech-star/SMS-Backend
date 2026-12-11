@extends('fees.layout')

@section('title', 'Fee invoice')
@section('label', 'Fee invoice')
@section('reference')
    Invoice {{ $record->invoice_no }}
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
        <caption class="label">As issued</caption>
        <tbody>
            <tr><th scope="row">Base charges</th><td>{{ $money($record->base_paisa) }}</td></tr>
            <tr><th scope="row">Concession</th><td>{{ $money(-((int) $record->discount_paisa)) }}</td></tr>
        </tbody>
        <tfoot><tr><th scope="row">Issued total</th><td>{{ $money($record->issued_paisa) }}</td></tr></tfoot>
    </table>
@endsection

@section('note')
    This invoice preserves the original charges. Use the challan or student ledger for the current balance.
@endsection
