<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use TelegramBotEssentials\Essence\Models\BotUser;
use TelegramBotEssentials\GatewayCard\Services\SmsForwarderSetup;
use TelegramBotEssentials\GatewayCard\Services\SmsParsers\BluBankParser;

beforeEach(function () {
    fakeTelegram();
    $this->bot = $this->makeBot();
    configureCardSettings($this->bot);
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.url' => 'https://shop.example/']);
    wHook()->setBot($this->bot);
});

it('builds a rule the app can import, signed with the bot secret', function () {
    $setup = app(SmsForwarderSetup::class);
    $rule = json_decode($setup->config(new BluBankParser), true)[0];

    expect($rule['url'])->toBe("https://shop.example/api/{$this->bot->unique_id}/gateway-card/sms")
        ->and($rule['sign_hmac_sha256'])->toBeTrue()
        ->and($rule['sign_hmac_sha256_secret'])->toBe(settings()->get('billing.gateways.card.sms_secret'))
        ->and(strlen($rule['sign_hmac_sha256_secret']))->toBe(40)
        ->and(json_decode(strtr($rule['template'], ['%sentStamp%' => '1', '%receivedStamp%' => '1']), true))->toHaveKey('text')
        ->and(preg_match('/'.$rule['sender'].'/', '+989999987641'))->toBe(1)
        ->and(preg_match('/'.$rule['sms_filter'].'/u', "بلو\nواریز پول"))->toBe(1);
});

it('keeps an existing secret', function () {
    settings()->set('billing.gateways.card.sms_secret', 'mine');

    expect(app(SmsForwarderSetup::class)->secret())->toBe('mine');
});

it('ships the app', function () {
    expect(hash_file('sha256', app(SmsForwarderSetup::class)->apkPath()))
        ->toBe('de52327a687494a272012849c4c906c50522528384fdfd14248082af4a3ee23f');
});

it('sends the files only to someone who may manage settings', function (bool $allowed) {
    settings()->set('billing.gateways.card.sms_bank', 'blu_bank');
    Gate::define('settings.manage', fn (BotUser $user) => $allowed);
    $this->makeBotUser($this->bot, 8801);

    $this->postWebhookUpdate($this->bot, $this->makeCallbackQueryUpdate(encodeCallback('SMS_FORWARDER', 'send'), 8801))->assertOk();

    $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendDocument'));
    expect($sent)->toHaveCount($allowed ? 2 : 0);
})->with([true, false]);
