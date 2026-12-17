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
<p><strong>Payment:</strong> {{ $record['paid_on'] ? 'Recorded on '.$record['paid_on'] : 'Not recorded yet' }}</p>
<p class="muted">This payslip shows the finalized calculation. Only a separately recorded payment changes the payment status.</p>
</body>
</html>
