<?php

namespace App\Jobs;

use App\Services\SchoolCashReport;
use App\Support\Money;
use App\Support\TelegramBalanceAnimation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendTelegramSchoolBalance implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public array $currencies) {}

    public static function dispatchFor(string $currency): void
    {
        if (config('services.telegram_payments.token') && config('services.telegram_payments.chat_id')) {
            self::dispatch([$currency])->onQueue('telegram-payments')->afterCommit();
        }
    }

    public function handle(SchoolCashReport $cashReport): void
    {
        $token = config('services.telegram_payments.token');
        $chatId = config('services.telegram_payments.chat_id');
        if (! $token || ! $chatId) {
            return;
        }

        $request = Http::connectTimeout(5)->timeout(15);
        $caBundle = storage_path('app/private/telegram-ca.pem');
        if (is_file($caBundle)) {
            $request->withOptions(['verify' => $caBundle]);
        }

        $url = 'https://api.telegram.org/bot'.$token.'/';
        $cache = Cache::store('database');
        $key = 'telegram-school-balance:'.hash('sha256', strstr($token, ':', true).'|'.$chatId);
        $gifId = config('services.telegram_payments.balance_gif_id');
        $animation = $gifId ? null : TelegramBalanceAnimation::render();
        $cache->lock($key.':lock', 60)->block(5, function () use ($cache, $key, $request, $url, $chatId, $cashReport, $gifId, $animation) {
            $month = today();
            $salary = $cashReport->salaryPaidForMonth($month);
            $balances = collect(['USD', 'KHR'])->merge($this->currencies)->unique()->map(function (string $currency) use ($cashReport, $month, $salary) {
                $netReceipts = $cashReport->netInvoiceReceiptsForMonth($month, $currency);
                $cash = $cashReport->currencyTotals($month, $currency);
                $salaryOutflow = $currency === 'USD' ? $salary['total'] : 0;
                $available = $cashReport->availableBalance($currency);
                if ($currency !== 'USD' && ! $available && ! $cash['receipts'] && ! $cash['refunds'] && ! $cash['expenses']) {
                    return null;
                }

                $amount = fn (int $cents) => Money::display($cents).' '.e($currency);

                $lines = [
                    '🧾 <b>Net Receipts This Month</b>'."\n".$amount($netReceipts),
                    '💰 <b>Money Available</b>'."\n".$amount($available),
                    '💸 <b>Money taken out</b>'."\n".$amount($cash['expenses'] + $salaryOutflow),
                ];
                if ($currency === 'USD') {
                    $lines[] = '💵 <b>Total salary paid</b>'."\n".$amount($salaryOutflow + $salary['early']);
                }

                return implode("\n\n", $lines);
            })->filter()->implode("\n\n");

            $message = [
                'chat_id' => $chatId,
                'parse_mode' => 'HTML',
                'protect_content' => true,
                'disable_notification' => true,
            ];
            $text = '💰 <b>School Balance</b> · '.$month->format('F Y')."\n\n".$balances;
            try {
                if ($gifId) {
                    $response = $request->post($url.'sendAnimation', $message + ['animation' => $gifId, 'caption' => $text]);
                } elseif ($animation) {
                    $response = (clone $request)->attach('animation', $animation, 'school-balance.gif')
                        ->post($url.'sendAnimation', $message + ['caption' => $text]);
                } else {
                    $response = $request->post($url.'sendMessage', $message + ['text' => $text]);
                }
            } catch (ConnectionException) {
                throw new RuntimeException('Could not connect to Telegram for the school balance.');
            }

            $messageId = $response->json('result.message_id');
            if (! $response->successful() || $response->json('ok') !== true || ! is_int($messageId) || $messageId <= 0) {
                throw new RuntimeException('Telegram did not confirm the school balance message (HTTP '.$response->status().').');
            }

            $previousMessage = $cache->get($key);
            $previousId = is_array($previousMessage) ? $previousMessage['id'] : $previousMessage;
            $cache->forever($key, ['id' => $messageId, 'animated' => (bool) ($gifId || $animation)]);
            if (! $previousId || $previousId === $messageId) {
                return;
            }

            $previous = ['chat_id' => $chatId, 'message_id' => $previousId];
            try {
                $deleted = $request->post($url.'deleteMessage', $previous);
                if ($deleted->json('ok') === true || str_contains((string) $deleted->json('description'), 'message to delete not found')) {
                    return;
                }

                // Older messages may fall outside Telegram's deletion window.
                $previousAnimated = is_array($previousMessage) && $previousMessage['animated'];
                $edited = $request->post($url.($previousAnimated ? 'editMessageCaption' : 'editMessageText'),
                    $previous + [($previousAnimated ? 'caption' : 'text') => 'See the latest school balance below.']);
                if ($edited->json('ok') === true) {
                    return;
                }
            } catch (ConnectionException) {
                // The replacement is already posted, so avoid retrying its delivery.
            }

            Log::warning('Could not retire the previous Telegram school balance message.');
        });
    }
}
