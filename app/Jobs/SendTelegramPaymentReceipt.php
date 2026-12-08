<?php

namespace App\Jobs;

use App\Models\FeePayment;
use App\Services\TuitionPaymentCoverage;
use App\Support\Money;
use Dompdf\Dompdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SendTelegramPaymentReceipt implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $paymentId) {}

    public function handle(): void
    {
        $token = config('services.telegram_payments.token');
        $chatId = config('services.telegram_payments.chat_id');
        $payment = FeePayment::with('fee.student')->find($this->paymentId);
        $student = $payment?->fee?->student;
        if (! $token || ! $chatId || ! $student) {
            return;
        }

        $entries = $payment->receipt_group
            ? FeePayment::with('fee')->where('receipt_group', $payment->receipt_group)->orderBy('id')->get()
            : collect([$payment]);
        $totals = $entries->groupBy('currency')->map(
            fn ($rows, $currency) => Money::display($rows->sum(fn ($row) => Money::cents($row->amount))).' '.$currency,
        )->implode(' + ');
        $period = app(TuitionPaymentCoverage::class)->receiptPeriodLabel($entries);
        $pdf = new Dompdf;
        $pdf->loadHtml(view('school.finance.receipt-pdf', compact('payment', 'student', 'entries', 'totals', 'period'))->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        $request = Http::connectTimeout(5)->timeout(20);
        $caBundle = storage_path('app/private/telegram-ca.pem');
        if (is_file($caBundle)) {
            $request->withOptions(['verify' => $caBundle]);
        }

        try {
            $filename = $payment->receipt_number.'.pdf';
            $response = $request->attach('document', $pdf->output(), $filename, ['Content-Type' => 'application/pdf'])
                ->post('https://api.telegram.org/bot'.$token.'/sendDocument', [
                    'chat_id' => $chatId,
                    'caption' => 'Scholar School · PDF payment receipt',
                    'protect_content' => 'true',
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not connect to Telegram for the PDF receipt.');
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the PDF receipt (HTTP '.$response->status().').');
        }

        SendTelegramSchoolBalance::dispatchFor($payment->currency);
    }

    public function failed(): void
    {
        SendTelegramSchoolBalance::dispatchFor('USD');
    }
}
