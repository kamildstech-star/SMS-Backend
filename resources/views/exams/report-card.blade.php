<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Private report card</title>
<style>
body { margin: 1cm; color: #182a3c; font-family: DejaVu Sans, sans-serif; font-size: 10pt; }
h1 { margin: 0; font-size: 21pt; }
h2 { margin: 12pt 0 5pt; font-size: 15pt; }
small { color: #516477; }
table { border-collapse: collapse; width: 100%; margin: 12pt 0; }
thead { display: table-header-group; }
tr { page-break-inside: avoid; }
th, td { text-align: left; border-bottom: 1px solid #cdd6e0; padding: 6pt; }
th { background: #edf3f9; }
</style>
</head>
<body>
<h1>{{ $exam->school_name }}</h1>
<h2>Student report card</h2>
<p>{{ $exam->name }} · {{ $exam->type_name }} · {{ $exam->term_name }} · {{ $exam->year_name }}</p>
<p><strong>{{ $result['name'] }}</strong> · {{ $result['admission_no'] }} · {{ $exam->class_name }} / {{ $exam->section_name }}</p>
<table>
<thead><tr><th>Subject</th><th>Status</th><th>Score</th><th>Maximum</th></tr></thead>
<tbody>
@foreach ($result['subjects'] as $subject)
<tr><td>{{ $subject['name'] }}</td><td>{{ ucfirst($subject['status']) }}</td>
<td>{{ $subject['score_hundredths'] === null ? '—' : number_format($subject['score_hundredths'] / 100, 2) }}</td>
<td>{{ number_format($subject['max_hundredths'] / 100, 2) }}</td></tr>
@endforeach
</tbody>
</table>
<p><strong>Total:</strong> {{ number_format($result['earned_hundredths'] / 100, 2) }} / {{ number_format($result['max_hundredths'] / 100, 2) }}</p>
<p><strong>Percentage:</strong> {{ $result['percentage_basis_points'] === null ? 'Not assessed' : number_format($result['percentage_basis_points'] / 100, 2).'%' }}
· <strong>Outcome:</strong> {{ ucfirst(str_replace('_', ' ', $result['outcome'])) }} · <strong>Grade:</strong> {{ $result['grade'] ?? 'Not assigned' }}</p>
<p><small>Private staff copy · Published revision {{ $result['revision'] }} · {{ $result['published_at'] }}</small></p>
</body>
</html>
