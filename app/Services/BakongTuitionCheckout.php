<?php

namespace App\Services;

use App\Support\Money;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BakongTuitionCheckout
{
    private const REQUEST_LIMIT_MESSAGE = 'Bakong has reached its daily verification limit. If you already paid, keep your bank receipt and check again tomorrow.';

    public function available(): bool
    {
        return filled(config('services.bakong.token'))
            && preg_match('/\A[a-z0-9_.-]+@[a-z0-9_.-]+\z/i', (string) config('services.bakong.account'))
            && strlen(config('services.bakong.account')) <= 32
            && preg_match('/\A[ -~]{1,25}\z/', trim((string) config('services.bakong.name')))
            && preg_match('/\A[ -~]{1,15}\z/', trim((string) config('services.bakong.city')))
            && class_exists(\XMLWriter::class);
    }

    public function create(array $totals): array
    {
        $totals = array_filter($totals);
        $currency = array_key_first($totals);
        $amount = $totals[$currency] ?? 0;
        if (count($totals) !== 1 || ! in_array($currency, ['USD', 'KHR'], true)
            || $amount <= 0 || ($currency === 'KHR' && $amount % 100 !== 0)) {
            $this->fail('Select a positive USD total or whole KHR total in one currency.');
        }

        $id = (string) Str::uuid();
        $created = now();
        $expires = $created->copy()->addMinute();
        $recipient = config('services.bakong.account');
        $payload = '000201010212'
            .$this->tag('29', $this->tag('00', $recipient))
            .'52045999'
            .$this->tag('53', $currency === 'USD' ? '840' : '116')
            .$this->tag('54', $currency === 'USD' ? Money::decimal($amount) : (string) intdiv($amount, 100))
            .'5802KH'
            .$this->tag('59', trim(config('services.bakong.name')))
            .$this->tag('60', trim(config('services.bakong.city')))
            .$this->tag('62', $this->tag('01', substr(str_replace('-', '', $id), 0, 24)))
            .$this->tag('99', $this->tag('00', (string) $created->getTimestampMs())
                .$this->tag('01', (string) $expires->getTimestampMs()))
            .'6304';
        $crc = 0xffff;
        foreach (unpack('C*', $payload) as $byte) {
            $crc ^= $byte << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = (($crc << 1) ^ (($crc & 0x8000) ? 0x1021 : 0)) & 0xffff;
            }
        }
        $payload .= sprintf('%04X', $crc);
        $expiration = $expires->getTimestamp();
        $sandbox = (bool) config('services.bakong.sandbox');

        return compact('id', 'payload', 'currency', 'amount', 'recipient', 'expiration', 'sandbox');
    }

    public function image(string $payload): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(260, 4), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($payload));
    }

    public function transaction(array $attempt): ?string
    {
        $limitKey = $this->requestLimitKey($attempt['sandbox']);
        if (Cache::has($limitKey)) {
            $this->failRequestLimit();
        }

        $host = $attempt['sandbox'] ? 'https://sit-api-bakong.nbc.gov.kh' : 'https://api-bakong.nbc.gov.kh';
        try {
            $request = Http::acceptJson()->withToken(config('services.bakong.token'))
                ->withoutRedirecting()->connectTimeout(3)->timeout(6);
            $caBundle = storage_path('app/private/bakong-ca.pem');
            if (is_file($caBundle)) {
                $request->withOptions(['verify' => $caBundle]);
            }
            $response = $request->post($host.'/v1/check_transaction_by_md5', ['md5' => md5($attempt['payload'])]);
        } catch (ConnectionException) {
            $this->fail('Bakong could not be reached. Check this payment again shortly.');
        }

        if (! $response->successful()) {
            $this->fail('Bakong could not verify this payment. Check the API configuration and try again.');
        }
        $code = $response->json('responseCode');
        $data = $response->json('data');
        $error = $response->json('errorCode');
        if ((string) $code === '1' && (string) $error === '17') {
            Cache::put($limitKey, true, now()->addMinutes(15));
            $this->failRequestLimit();
        }
        if ((string) $code === '1' && $data === null && ((string) $error === '1'
            || ($error === null && str_contains(strtolower((string) $response->json('responseMessage')), 'not be found')))) {
            return null;
        }
        $hash = $data['hash'] ?? '';
        if ($code !== 0 || ! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/i', $hash)
            || ($data['toAccountId'] ?? null) !== $attempt['recipient']
            || ($data['currency'] ?? null) !== $attempt['currency']
            || ! is_numeric($data['amount'] ?? null)
            || abs((float) $data['amount'] - $attempt['amount'] / 100) > 0.000001) {
            $this->fail('Bakong did not return a matching payment. Check the transaction before collecting again.');
        }

        return strtolower($hash);
    }

    public function ensureCanStart(): void
    {
        if ($this->isLimited()) {
            $this->failRequestLimit();
        }
    }

    public function isLimited(): bool
    {
        return Cache::has($this->requestLimitKey((bool) config('services.bakong.sandbox')));
    }

    private function failRequestLimit(): never
    {
        throw ValidationException::withMessages(['bakong_limit' => __(self::REQUEST_LIMIT_MESSAGE)]);
    }

    private function requestLimitKey(bool $sandbox): string
    {
        return 'bakong:request-limit:'.($sandbox ? 'sandbox:' : 'production:')
            .hash('sha256', (string) config('services.bakong.token'));
    }

    private function tag(string $id, string $value): string
    {
        return $id.sprintf('%02d', strlen($value)).$value;
    }

    public function fail(string $message): never
    {
        throw ValidationException::withMessages(['bakong' => __($message)]);
    }
}
