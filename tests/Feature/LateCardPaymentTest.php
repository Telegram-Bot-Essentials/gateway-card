<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use TelegramBotEssentials\Billing\Console\Commands\MarkOverdueInvoicesAsFailed;
use TelegramBotEssentials\Billing\Models\Invoice;
use TelegramBotEssentials\Essence\Models\BotUser;
use TelegramBotEssentials\Essence\Models\TelegramUser;
use TelegramBotEssentials\GatewayCard\Models\ToCardAttempt;
use TelegramBotEssentials\GatewayCard\Models\UnmatchedCardSms;
use TelegramBotEssentials\GatewayCard\Services\CardReview;
use TelegramBotEssentials\GatewayCard\Services\CardSmsMatcher;

/*
 * The overdue job fails an invoice a day after it was made, but the member
 * still has the card number and can pay later. A receipt that comes after
 * is taken like one on time: a reviewer or the bank SMS settles it, and
 * settling it pays the failed invoice.
 */

beforeEach(function () {
    $factory = new Factory;
    $factory->fake([
        '*/sendMessage*' => Http::response(['ok' => true, 'result' => ['message_id' => 91, 'date' => 0, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => 'x']]),
        '*' => Http::response(['ok' => true, 'result' => true]),
    ]);
    Http::swap($factory);

    $this->bot = $this->makeBot();
    configureCardSettings($this->bot);

    $this->memberPeerId = random_int(100000, 999999999);
    TelegramUser::factory()->create(['peer_id' => $this->memberPeerId]);
    $this->member = BotUser::factory()->create(['bot_id' => $this->bot->id, 'telegram_user_peer_id' => $this->memberPeerId]);
    $this->reviewer = $this->makeBotUser($this->bot, 8812);

    $this->invoice = Invoice::create([
        'bot_id' => $this->bot->id,
        'bot_user_id' => $this->member->id,
        'price' => '185000',
        'payable_type' => BotUser::class,
        'payable_id' => $this->member->id,
    ]);

    // The member picks card payment and gets the card number.
    $this->postWebhookUpdate($this->bot, $this->makeCallbackQueryUpdate(
        encodeCallback('CARD_PAYMENT', 'toCard', [$this->invoice->id]),
        $this->memberPeerId,
    ))->assertOk();
});

function letInvoiceGoOverdue(Invoice $invoice): void
{
    DB::table('invoices')->where('id', $invoice->id)->update(['created_at' => now()->subDays(2)]);

    test()->artisan(MarkOverdueInvoicesAsFailed::class)->assertSuccessful();
}

function sendTextReceipt(int $peerId): void
{
    test()->postWebhookUpdate(test()->bot, test()->makeMessageUpdate('paid, receipt 0758987', $peerId))->assertOk();
}

it('fails the invoice and closes the card payment when no receipt came in a day', function () {
    letInvoiceGoOverdue($this->invoice);

    expect($this->invoice->fresh()->status)->toBe('failed')
        ->and($this->invoice->fresh()->paymentAttempt->status)->toBe(ToCardAttempt::STATUS_CANCELLED);
});

it('opens the card payment again for review when the receipt comes after the invoice failed', function () {
    letInvoiceGoOverdue($this->invoice);

    sendTextReceipt($this->memberPeerId);

    $attempt = $this->invoice->fresh()->paymentAttempt;
    expect($attempt->status)->toBeNull()
        ->and($attempt->received_at)->not->toBeNull()
        ->and(app(CardReview::class)->isPending($attempt))->toBeTrue();
});

it('pays the failed invoice when a reviewer accepts the late payment', function () {
    letInvoiceGoOverdue($this->invoice);
    sendTextReceipt($this->memberPeerId);

    $accepted = app(CardReview::class)->accept($this->invoice->fresh()->paymentAttempt, $this->reviewer);

    expect($accepted)->toBeTrue()
        ->and($this->invoice->fresh()->status)->toBe('paid')
        ->and($this->invoice->fresh()->paymentAttempt->status)->toBe('succeed');
});

it('pays the failed invoice when its bank SMS came just before the late receipt', function () {
    letInvoiceGoOverdue($this->invoice);
    UnmatchedCardSms::create([
        'bot_id' => $this->bot->id,
        'amount' => '185000',
        'raw_text' => bluBankSms('1850000'),
        'received_at' => now(),
    ]);

    sendTextReceipt($this->memberPeerId);

    expect($this->invoice->fresh()->status)->toBe('paid')
        ->and(UnmatchedCardSms::count())->toBe(0);
});

it('leaves the invoice pending past a day while its receipt waits for review', function () {
    sendTextReceipt($this->memberPeerId);

    letInvoiceGoOverdue($this->invoice);

    expect($this->invoice->fresh()->status)->toBe('pending')
        ->and(app(CardReview::class)->isPending($this->invoice->fresh()->paymentAttempt))->toBeTrue();
});

it('does not reopen a card payment the member cancelled while the invoice is still open', function () {
    $attempt = $this->invoice->fresh()->paymentAttempt;
    $attempt->close(ToCardAttempt::STATUS_CANCELLED);

    expect($attempt->fresh()->reopenForLateReceipt())->toBeFalse()
        ->and($attempt->fresh()->status)->toBe(ToCardAttempt::STATUS_CANCELLED);
});

it('keeps a parked bank SMS when it could not settle the payment', function () {
    $attempt = makePendingAttempt($this->bot, '365000', now());
    DB::table('invoices')->where('id', $attempt->invoice->id)->update(['status' => 'paid']);
    UnmatchedCardSms::create([
        'bot_id' => $this->bot->id,
        'amount' => '365000',
        'raw_text' => bluBankSms('3650000'),
        'received_at' => now(),
    ]);

    app(CardSmsMatcher::class)->matchPendingSms($attempt->fresh());

    expect(UnmatchedCardSms::count())->toBe(1);
});
