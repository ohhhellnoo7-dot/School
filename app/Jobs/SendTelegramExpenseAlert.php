<?php

namespace App\Jobs;

use App\Models\SchoolExpense;
use App\Models\TeacherAdvanceRequest;
use App\Support\Money;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SendTelegramExpenseAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $recordId, public bool $isRequest) {}

    public static function dispatchFor(SchoolExpense|TeacherAdvanceRequest $record): void
    {
        if (config('services.telegram_payments.token') && config('services.telegram_payments.chat_id')) {
            self::dispatch($record->id, $record instanceof TeacherAdvanceRequest)
                ->onQueue('telegram-payments')->afterCommit();
        }
    }

    public function handle(): void
    {
        $token = config('services.telegram_payments.token');
        $chatId = config('services.telegram_payments.chat_id');
        if (! $token || ! $chatId) {
            return;
        }

        $record = $this->isRequest
            ? TeacherAdvanceRequest::with('teacher')->find($this->recordId)
            : SchoolExpense::with(['recorder', 'employee'])->find($this->recordId);
        if (! $record) {
            return;
        }
        $text = $record instanceof TeacherAdvanceRequest ? $this->requestMessage($record) : $this->expenseMessage($record);

        $request = Http::connectTimeout(5)->timeout(15);
        $caBundle = storage_path('app/private/telegram-ca.pem');
        if (is_file($caBundle)) {
            $request->withOptions(['verify' => $caBundle]);
        }

        try {
            $response = $request->post('https://api.telegram.org/bot'.$token.'/sendMessage', [
                'chat_id' => $chatId,
                'protect_content' => true,
                'parse_mode' => 'HTML',
                'text' => $text,
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not connect to Telegram for the school expense alert.');
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the school expense alert (HTTP '.$response->status().').');
        }

        SendTelegramSchoolBalance::dispatchFor($record instanceof SchoolExpense ? $record->currency : 'USD');
    }

    public function failed(): void
    {
        SendTelegramSchoolBalance::dispatchFor('USD');
    }

    private function expenseMessage(SchoolExpense $expense): string
    {
        $advance = $expense->employee_id
            ? TeacherAdvanceRequest::where('school_expense_id', $expense->id)->first()
            : null;

        return implode("\n", array_filter([
            $expense->employee_id ? '💸 <b>Employee payout recorded</b>' : '💸 <b>School expense recorded</b>',
            '<b>Amount:</b> '.Money::display(Money::cents($expense->amount)).' '.e($expense->currency),
            $expense->employee ? '<b>Paid to:</b> '.e($expense->employee->name) : null,
            '<b>Recorded by:</b> '.e($expense->recorder?->name ?? 'Unknown'),
            '<b>Expense date:</b> '.$expense->spent_on->format('d M Y'),
            '<b>Recorded at:</b> '.$expense->created_at->format('d M Y, g:i A T'),
            '<b>Reason:</b> '.e($advance?->reason ?: ($expense->note ?: 'No reason provided')),
        ]));
    }

    private function requestMessage(TeacherAdvanceRequest $advance): string
    {
        return implode("\n", [
            $advance->salary_month ? '📩 <b>Early salary requested</b>' : '📩 <b>Salary advance requested</b>',
            '<b>Requested by:</b> '.e($advance->teacher?->name ?? 'Unknown'),
            '<b>Amount requested:</b> '.Money::display($advance->amount_cents).' USD',
            '<b>Submitted at:</b> '.$advance->created_at->format('d M Y, g:i A T'),
            '<b>Status at submission:</b> Awaiting administrator confirmation',
            '<b>Reason:</b> '.e($advance->reason),
            'The balance changes only after an administrator records the payout in Reports → Expenses.',
        ]);
    }
}
