<?php

namespace App\Jobs;

use App\Models\FeePayment;
use App\Services\TuitionPaymentCoverage;
use App\Support\DefaultAvatar;
use App\Support\Money;
use App\Support\TelegramPaymentCard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class SendTelegramPaymentAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $paymentId) {}

    public static function dispatchFor(FeePayment $payment): void
    {
        if (in_array($payment->method, ['cash', 'qr'], true)
            && config('services.telegram_payments.token')
            && config('services.telegram_payments.chat_id')) {
            self::dispatch($payment->id)->onQueue('telegram-payments')->afterCommit();
        }
    }

    public function failed(): void
    {
        SendTelegramSchoolBalance::dispatchFor('USD');
    }

    public function handle(): void
    {
        $token = config('services.telegram_payments.token');
        $chatId = config('services.telegram_payments.chat_id');
        if (! $token || ! $chatId) {
            return;
        }

        $payment = FeePayment::with('fee.student.schoolClass', 'fee.student.parent', 'fee.student.user')->find($this->paymentId);
        $student = $payment?->fee?->student;
        if (! $student) {
            return;
        }

        $receipts = $payment->receipt_group
            ? FeePayment::where('receipt_group', $payment->receipt_group)->orderBy('id')->get()
            : collect([$payment]);
        $totals = $receipts->groupBy('currency')->map(
            fn ($rows, $currency) => Money::decimal($rows->sum(fn ($row) => Money::cents($row->amount))).' '.$currency,
        )->implode(' + ');
        $period = app(TuitionPaymentCoverage::class)->receiptPeriodLabel($receipts);
        $parent = $student->parent;
        $studentDetails = implode(' · ', array_filter([$student->student_number, $student->schoolClass?->grade_section]));
        $parentDetails = $parent
            ? trim($parent->name.' '.($parent->profile_number ? '· '.$parent->profile_number : ''))
            : 'No parent profile linked';
        $hasKhqrHash = $payment->method === 'qr' && is_string($payment->reference)
            && preg_match('/\A[a-f0-9]{64}\z/i', $payment->reference) === 1;
        $method = match (true) {
            $hasKhqrHash => 'Bakong KHQR',
            $payment->method === 'qr' => 'QR payment',
            default => 'Cash',
        };
        $referenceLabel = $hasKhqrHash ? 'KHQR transaction hash' : 'Transaction ID';
        $reference = $payment->reference ?: ($payment->receipt_group ?: $payment->receipt_number);
        $caption = implode("\n", [
            '✅ <b>Scholar School · Payment Confirmed</b>',
            '<b>Amount paid:</b> '.e($totals),
            'Payment method: '.$method,
            ...($period !== '' ? ['Tuition period: '.e($period)] : []),
            'Paid on: '.$payment->paid_on->format('M j, Y'),
            '',
            '<b>Student profile</b>',
            e(Str::limit($student->name, 100)),
            e(Str::limit($studentDetails, 100)),
            '',
            '<b>Parent / guardian profile</b>',
            e(Str::limit($parentDetails, 150)),
            '',
            $referenceLabel.': <code>'.e(Str::limit($reference, 255)).'</code>',
        ]);

        try {
            $request = Http::connectTimeout(5)->timeout(15);
            $caBundle = storage_path('app/private/telegram-ca.pem');
            if (is_file($caBundle)) {
                $request->withOptions(['verify' => $caBundle]);
            }
            $banner = file_get_contents(public_path('images/payment-alert-campus.jpg'));
            $studentPhoto = $this->profilePhoto('local', $student->user?->profile_photo_path)
                ?? $this->profilePhoto('public', $student->photo)
                ?? file_get_contents(public_path(DefaultAvatar::path('student', $student->gender ?: $student->user?->gender)));
            $parentPhoto = $parent
                ? ($this->profilePhoto('local', $parent->profile_photo_path)
                    ?? file_get_contents(public_path(DefaultAvatar::path($parent->role, $parent->gender))))
                : null;
            $profiles = [
                ['Student profile', Str::limit($student->name, 100), Str::limit($studentDetails, 100), $studentPhoto],
            ];
            if ($parentPhoto) {
                $profiles[] = ['Parent / guardian profile', Str::limit($parent->name, 100), $parent->profile_number ?? '', $parentPhoto];
            }
            $card = TelegramPaymentCard::render($banner, $profiles);
            $response = $request->attach('photo', $card, 'scholar-school.jpg')
                ->post('https://api.telegram.org/bot'.$token.'/sendPhoto', [
                    'chat_id' => $chatId,
                    'protect_content' => 'true',
                    'caption' => $caption,
                    'parse_mode' => 'HTML',
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not connect to Telegram for the payment alert.');
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the payment alert (HTTP '.$response->status().').');
        }

        SendTelegramPaymentReceipt::dispatch($payment->id)->onQueue('telegram-payments');
    }

    private function profilePhoto(string $disk, ?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $storage = Storage::disk($disk);
        if (! $storage->exists($path) || $storage->size($path) > 10_000_000) {
            return null;
        }

        return $storage->get($path);
    }
}
