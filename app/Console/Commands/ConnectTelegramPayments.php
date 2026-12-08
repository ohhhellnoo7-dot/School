<?php

namespace App\Console\Commands;

use App\Jobs\SendTelegramPaymentAlert;
use App\Jobs\SendTelegramSchoolBalance;
use App\Models\FeePayment;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ConnectTelegramPayments extends Command
{
    protected $signature = 'telegram:connect-payments {--resend= : Reference of a confirmed payment to send to the paired chat}';

    protected $description = 'Pair a private Telegram chat for school-fee alerts and verify delivery';

    public function handle(): int
    {
        $token = trim((string) $this->secret('Enter the replacement bot token from BotFather', false));
        if (! preg_match('/\A[0-9]+:[A-Za-z0-9_-]+\z/', $token)) {
            $this->error('Enter a valid BotFather token.');

            return self::FAILURE;
        }

        $code = 'pair-'.bin2hex(random_bytes(8));
        $this->line('Send this message in the private chat with your bot: '.$code);
        $this->ask('Press Enter after sending it');

        try {
            $api = Http::baseUrl('https://api.telegram.org/bot'.$token)->connectTimeout(5)->timeout(15);
            $caBundle = storage_path('app/private/telegram-ca.pem');
            if (is_file($caBundle)) {
                $api->withOptions(['verify' => $caBundle]);
            }
            $updates = $api->get('getUpdates', ['allowed_updates' => '["message"]']);
            if (! $updates->successful() || $updates->json('ok') !== true) {
                $this->error('Telegram could not read bot messages (HTTP '.$updates->status().'). Check the token and whether another integration is receiving updates.');

                return self::FAILURE;
            }

            $chats = collect($updates->json('result'))
                ->pluck('message')->filter(fn ($message) => data_get($message, 'chat.type') === 'private'
                    && data_get($message, 'text') === $code)
                ->pluck('chat.id')->unique()->values();
            if ($chats->count() !== 1) {
                $this->error('Telegram did not return the pairing message. Run the command again and send the new code in the private bot chat.');

                return self::FAILURE;
            }
            $chatId = $chats->sole();
            $test = $api->post('sendMessage', [
                'chat_id' => $chatId,
                'text' => 'Scholar School payment alerts are connected.',
            ]);
            if (! $test->successful() || $test->json('ok') !== true) {
                $this->error('Telegram rejected the test message (HTTP '.$test->status().').');

                return self::FAILURE;
            }
        } catch (ConnectionException) {
            $this->error('Could not connect to Telegram. Check network access and retry.');

            return self::FAILURE;
        }

        $path = app()->environmentFilePath();
        $environment = File::exists($path) ? File::get($path) : '';
        $environment = preg_replace('/^\h*(?:export\h+)?TELEGRAM_PAYMENT_(?:BOT_TOKEN|CHAT_ID)\h*=.*(?:\R|$)/m', '', $environment);
        File::replace($path, rtrim($environment)."\nTELEGRAM_PAYMENT_BOT_TOKEN={$token}\nTELEGRAM_PAYMENT_CHAT_ID={$chatId}\n", 0600);
        config([
            'services.telegram_payments.token' => $token,
            'services.telegram_payments.chat_id' => $chatId,
        ]);
        $this->call('config:clear');
        $this->call('queue:restart');
        $this->info('Private Telegram chat connected. The test message was delivered.');

        if ($reference = $this->option('resend')) {
            $payment = FeePayment::whereIn('method', ['cash', 'qr'])
                ->where('reference', $reference)->orderBy('id')->first();
            if (! $payment) {
                $this->error('No confirmed payment matched that reference.');

                return self::FAILURE;
            }

            try {
                (new SendTelegramPaymentAlert($payment->id))->handle();
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            $this->info('The saved payment alert was sent.');
        } else {
            SendTelegramSchoolBalance::dispatchFor('USD');
        }

        return self::SUCCESS;
    }
}
