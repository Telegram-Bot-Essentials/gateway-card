<?php

namespace TelegramBotEssentials\GatewayCard\Models;

use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use TelegramBotEssentials\Billing\Models\Abstract\PaymentAttempt;
use TelegramBotEssentials\Billing\Models\Invoice;
use TelegramBotEssentials\Essence\Models\MessageMeta;
use TelegramBotEssentials\Essence\Support\WebhookContext;
use TelegramBotEssentials\Essence\Traits\HasMessageMeta;
use TelegramBotEssentials\GatewayCard\Services\UniqueAmountResolver;

/**
 * @property int $id
 * @property string $card_number
 * @property string $amount
 * @property string|null $received_amount
 * @property Carbon|string|null $received_at
 * @property string|null $info_text
 * @property string|null $info_photo_path
 * @property string|null $reject_reason
 * @property string|null $status
 * @property-read Invoice|null $invoice
 * @property-read MessageMeta|null $messageMeta
 */
class ToCardAttempt extends PaymentAttempt
{
    use HasMessageMeta;

    /** The member backed out of paying, or the invoice was settled another way. */
    public const STATUS_CANCELLED = 'cancelled';

    /** The member started a fresh card attempt for the same invoice. */
    public const STATUS_SUPERSEDED = 'superseded';

    protected $guarded = [
        'id',
        'updated_at',
        'deleted_at',
        'created_at',
    ];

    /**
     * Ends an attempt that will never be paid or reviewed, so it stops
     * counting as a pending payment. Attempts already resolved (succeed /
     * failed / closed) are left alone.
     */
    public function close(string $status): void
    {
        if ($this->status !== null) {
            return;
        }

        $this->status = $status;
        $this->save();
    }

    /** The member sent their receipt, and no reviewer or bank SMS has settled it yet. */
    public function awaitsReview(): bool
    {
        return $this->status === null && $this->received_at !== null;
    }

    /**
     * Takes a receipt for an invoice that failed while the member still had
     * the card number: the overdue job fails it after a day and closes this
     * attempt with it, but a transfer can come later. The attempt opens
     * again, so a reviewer or the bank SMS settles it like one on time, and
     * settling it pays the failed invoice. True when it was reopened.
     */
    public function reopenForLateReceipt(): bool
    {
        if ($this->status !== self::STATUS_CANCELLED || $this->invoice?->getAttribute('status') !== 'failed') {
            return false;
        }

        $this->status = null;
        $this->save();

        tbeLog('gateway-card')->info('Card payment #{attempt_id} reopened: its receipt came after invoice #{invoice_id} failed', [
            'attempt_id' => $this->getKey(),
            'invoice_id' => $this->invoice->getKey(),
        ]);

        return true;
    }

    protected function attemptSucceedHook(): void
    {
        $this->creditExtraAmountToWallet();
    }

    protected function attemptFailedHook(): void
    {
        $this->setAttribute('rejected_at', now());
        $this->save();
    }

    public function getInfoPhotoAttribute(): ?string
    {
        if (! $this->info_photo_path) {
            return null;
        }

        $disk = Storage::disk(config('tbe-gateway-card.disk', 'local'));

        return $disk->exists($this->info_photo_path) ? $disk->get($this->info_photo_path) : null;
    }

    /**
     * The unique-amount offset (amount minus the invoice's real price) only
     * becomes the member's money once the payment is confirmed - crediting
     * earlier would hand it out without any transfer. Wallet::addAmount()
     * acts on the ambient webhook user, but the manual admin-accept path
     * runs as the admin, so switch to the paying member for the credit and
     * restore afterwards. A failure here (e.g. Telegram hiccup while
     * addAmount() notifies the member) must not stop the payment itself
     * from being marked succeeded.
     */
    private function creditExtraAmountToWallet(): void
    {
        $extra = BigDecimal::of($this->amount)->minus($this->invoice->price);

        if (! $extra->isPositive() || ! app(UniqueAmountResolver::class)->canCreditWallet()) {
            return;
        }

        // apply() clears the live context first, which would wipe the real
        // Update and request state out from under a caller that is already
        // running as this member (their own proof submission), so only
        // switch when the ambient user is someone else - the admin.
        $switchContext = ! (wHook()->check() && wHook()->user()->getKey() === $this->invoice->bot_user_id);
        $originalContext = $switchContext ? WebhookContext::capture() : null;

        try {
            if ($switchContext) {
                (new WebhookContext(
                    botId: $this->invoice->bot_id,
                    botUserId: $this->invoice->bot_user_id,
                    bot: $this->invoice->bot,
                    botUser: $this->invoice->botUser,
                ))->apply();
            }

            wallet()->addAmount((string) $extra);
        } catch (\Throwable $e) {
            tbeLog('gateway-card')->error('Could not credit the unique-amount extra {extra_amount} of card payment #{attempt_id} to the wallet', [
                'attempt_id' => $this->getKey(),
                'extra_amount' => (string) $extra,
                'exception' => $e,
            ]);
        } finally {
            $originalContext?->apply();
        }
    }
}
