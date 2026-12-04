<?php

namespace TelegramBotEssentials\GatewayCard\Services;

use Illuminate\Support\Str;
use TelegramBotEssentials\GatewayCard\Services\SmsParsers\BankSmsParser;

/**
 * Everything an admin needs to set up the phone that forwards bank SMS: the
 * SMS Forwarder app and a backup file it can import.
 */
class SmsForwarderSetup
{
    public const APP_VERSION = '2.4.0';

    public const APP_URL = 'https://github.com/bogkonstantin/android_income_sms_gateway_webhook/releases/tag/v'.self::APP_VERSION;

    public function apkPath(): string
    {
        return dirname(__DIR__, 2).'/resources/sms-forwarder/sms-forwarder-'.self::APP_VERSION.'.apk';
    }

    /** The bot's webhook secret, created on first use. */
    public function secret(): string
    {
        $secret = settings()->get('billing.gateways.card.sms_secret');

        if (! is_string($secret) || $secret === '') {
            $secret = Str::random(40);
            settings()->set('billing.gateways.card.sms_secret', $secret);
        }

        return $secret;
    }

    /** The app's import format: a JSON list of forwarding rules. */
    public function config(BankSmsParser $parser): string
    {
        $bot = wHook()->bot();
        // From app.url, not the current request: a self-hosted Bot API may
        // reach the app on a host the phone cannot.
        $url = rtrim(config()->string('app.url'), '/').route('gateway-card.sms', ['bot' => $bot->unique_id], false);

        return json_encode([[
            // Stable per bot, so importing again replaces the rule.
            'key' => 'gateway-card-'.$bot->unique_id,
            'sender' => $parser->senderPattern(),
            'is_sender_regex' => true,
            'sms_filter' => $parser->textFilter(),
            'url' => $url,
            'sim_slot' => 0, // any SIM
            'template' => "{\n  \"from\":\"%from%\",\n  \"text\":\"%text%\",\n  \"sentStamp\":%sentStamp%,\n  \"receivedStamp\":%receivedStamp%,\n  \"sim\":\"%sim%\"\n}",
            'headers' => '{"User-agent":"SMS Forwarder App"}',
            'retries_number' => 10,
            'ignore_ssl' => false,
            'chunked_mode' => false,
            'is_sms_enabled' => true,
            'sign_hmac_sha256' => true,
            'sign_hmac_sha256_secret' => $this->secret(),
            'store_failed' => false,
            'local_mode' => false,
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
