<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Staff payslip · {{ $record['month'] }}</title>
<style>
@page { margin: 36pt; }
body { font-family: 'DejaVu Sans', sans-serif; color: #162638; font-size: 10pt; }
h1 { font-size: 23pt; margin-bottom: 2pt; }
p { margin: 6pt 0; }
table { border-collapse: collapse; width: 100%; margin: 13pt 0; }
th, td { padding: 7pt; border-bottom: 1px solid #c9d4df; text-align: left; }
thead th { background: #edf2f6; }
.amount { text-align: right; white-space: nowrap; }
.total { color: #0e6156; font-size: 13pt; font-weight: bold; }
.muted { color: #506373; }
</style>
</head>
<body>
<p class="muted">PRIVATE · FINALIZED PAYROLL</p>
<h1>Staff payslip</h1>
<p>{{ $record['school_name'] }} · Payroll period {{ $record['month'] }}</p>
<p><strong>Staff member:</strong> {{ $record['staff_name'] }} ({{ $record['employee_no'] }})</p>
<p><strong>Payslip ID:</strong> {{ $record['id'] }} · <strong>Finalized on:</strong> {{ $record['finalized_on'] }}</p>
<table>
    <thead><tr><th scope="col">Component</th><th scope="col">Type</th><th scope="col" class="amount">Amount</th></tr></thead>
    <tbody>
        <tr><th scope="row">Base salary</th><td>Earnings</td><td class="amount">{{ $money($record['base_paisa']) }}</td></tr>
        @foreach ($record['items'] as $item)
        <tr>
            <th scope="row">{{ $item['name'] }} ({{ $item['code'] }})</th>
            <td>{{ ucfirst($item['kind']) }}</td>
            <td class="amount">{{ $money($item['amount_paisa']) }}</td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr><th scope="row" colspan="2">Total allowances</th><td class="amount">{{ $money($record['allowances_paisa']) }}</td></tr>
        <tr><th scope="row" colspan="2">Total deductions</th><td class="amount">{{ $money($record['deductions_paisa']) }}</td></tr>
        <tr class="total"><th scope="row" colspan="2">Net salary</th><td class="amount">{{ $money($record['net_paisa']) }}</td></tr>
    </tfoot>
</table>
<p><strong>Payment:</strong> {{ $record['paid_on'] ? 'Original payment recorded on '.$record['paid_on'] : ($record['net_paisa'] === 0 ? 'No cash due on original calculation' : 'No original payment recorded') }}</p>
@if ($reconciliation)
<h2>Subsequent settlement summary</h2>
<table>
    <tbody>
        <tr><th scope="row">Approved increases</th><td class="amount">{{ $money($reconciliation['correction_increase_paisa']) }}</td></tr>
        <tr><th scope="row">Approved decreases</th><td class="amount">{{ $money($reconciliation['correction_decrease_paisa']) }}</td></tr>
        <tr><th scope="row">Adjusted obligation</th><td class="amount">{{ $money($reconciliation['adjusted_expense_paisa']) }}</td></tr>
        <tr><th scope="row">Advance recovered</th><td class="amount">{{ $money($reconciliation['advance_recovered_paisa']) }}</td></tr>
        <tr><th scope="row">Salary cash recorded</th><td class="amount">{{ $money($reconciliation['cash_paid_paisa']) }}</td></tr>
        <tr><th scope="row">Cash outstanding</th><td class="amount">{{ $money($reconciliation['outstanding_paisa']) }}</td></tr>
        <tr><th scope="row">Credit / overpayment</th><td class="amount">{{ $money($reconciliation['credit_paisa']) }}</td></tr>
    </tbody>
</table>
@endif
<p class="muted">This document preserves the original finalized calculation. Use the payroll settlement ledger for later approved changes, recoveries and any additional payment records.</p>
</body>
</html>
