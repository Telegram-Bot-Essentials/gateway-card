<?php

namespace TelegramBotEssentials\GatewayCard\Telegram\CallbackQueries\Admin;

use Telegram\Bot\FileUpload\InputFile;
use TelegramBotEssentials\Essence\Telegram\CallbackQueries\CallbackQuery;
use TelegramBotEssentials\GatewayCard\Services\SmsForwarderSetup;
use TelegramBotEssentials\GatewayCard\Services\SmsParsers\BankSmsParserFactory;

class SmsForwarderQuery extends CallbackQuery
{
    protected string $type = 'SMS_FORWARDER';

    // The files carry the webhook secret: whoever holds it can confirm
    // payments, so this needs the same right as reading the settings.
    protected ?string $ability = 'settings.manage';

    public function send(): void
    {
        $bank = settings()->get('billing.gateways.card.sms_bank');
        $parser = BankSmsParserFactory::make(is_string($bank) ? $bank : null);

        if (! $parser) {
            $this->answer(__('tbe-gateway-card::settings.forwarder.no_bank'));

            return;
        }

        $this->answer();

        $setup = app(SmsForwarderSetup::class);
        $chatId = wHook()->user()->telegramUser?->getAttribute('peer_id');

        wHook()->api()->sendDocument([
            'chat_id' => $chatId,
            'document' => InputFile::create($setup->apkPath(), 'sms-forwarder-'.SmsForwarderSetup::APP_VERSION.'.apk'),
            'caption' => __('tbe-gateway-card::settings.forwarder.app', ['url' => SmsForwarderSetup::APP_URL]),
        ]);

        wHook()->api()->sendDocument([
            'chat_id' => $chatId,
            'document' => InputFile::createFromContents($setup->config($parser), 'sms-gateway.json'),
            'caption' => __('tbe-gateway-card::settings.forwarder.config'),
        ]);
    }
}
