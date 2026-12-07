<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payment Receipt</title>
    <style>
        body { font: 10pt "DejaVu Sans", sans-serif; color: #183342; }
        header { background: #e7f4ed; padding: 16pt; margin-bottom: 18pt; }
        h1 { margin: 4pt 0; font-size: 22pt; }
        p { margin: 5pt 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 16pt; }
        th, td { padding: 8pt; text-align: left; border-bottom: 1px solid #d6e4df; }
        th { background: #eef5f2; }
        .amount { text-align: right; white-space: nowrap; }
    </style>
</head>
<body>
    <header>
        <strong>{{ config('finance.school_name') }}</strong>
        <h1>Payment Receipt</h1>
        <p>{{ $payment->receipt_number }}</p>
    </header>
    <p><b>Student</b> {{ $student->name }} · {{ $student->student_number }}</p>
    <p><b>Paid on</b> {{ $payment->paid_on->format('d M Y') }}</p>
    <p><b>Payment method</b> {{ match ($payment->method) { 'cash' => 'Cash', 'qr' => 'QR payment', default => $payment->method } }}</p>
    @if($period !== '')
        <p><b>Tuition period</b> {{ $period }}</p>
    @endif
    @if($payment->reference)
        <p><b>Reference</b> {{ $payment->reference }}</p>
    @endif
    <table>
        <thead><tr><th>Invoice</th><th>Charge</th><th class="amount">Amount received</th></tr></thead>
        <tbody>
            @foreach($entries as $entry)
                <tr>
                    <td>{{ $entry->fee?->display_number }}</td>
                    <td>{{ $entry->fee?->description }}</td>
                    <td class="amount">{{ \App\Support\Money::display(\App\Support\Money::cents($entry->amount)) }} {{ $entry->currency }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot><tr><th colspan="2">Total received</th><th class="amount">{{ $totals }}</th></tr></tfoot>
    </table>
</body>
</html>
