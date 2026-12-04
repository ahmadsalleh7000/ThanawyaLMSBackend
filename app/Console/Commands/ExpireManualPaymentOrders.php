<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\EmailDeliveryService;
use App\Services\ManualPaymentSettingsService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class ExpireManualPaymentOrders extends Command
{
    protected $signature = 'payments:expire-manual-orders';

    protected $description = 'Expire abandoned manual-transfer orders and release coupon reservations';

    public function handle(ManualPaymentSettingsService $settings, EmailDeliveryService $emails): int
    {
        $expired = 0;
        $expire = function ($orders, string $fromStatus) use (&$expired, $emails): void {
            foreach ($orders as $order) {
                // Re-check the status in the update itself: a receipt may have arrived after this
                // batch was read, and must not be overwritten.
                $changed = Order::whereKey($order->id)->where('status', $fromStatus)
                    ->update(['status' => 'expired', 'failed_at' => now()]);
                if (! $changed) {
                    continue;
                }
                $order->redemption?->update(['status' => 'released']);
                $order->user->userNotifications()->create([
                    'type' => 'payment', 'title' => 'Payment order expired', 'title_ar' => 'انتهت مهلة طلب الدفع',
                    'message' => 'Create a new order if you still want to enroll.', 'message_ar' => 'أنشئ طلباً جديداً إذا كنت لا تزال ترغب في التسجيل.',
                    'action_url' => '/courses',
                ]);
                $emails->queue($order->user, 'payment_expired', ['order' => $order->public_id]);
                $expired++;
            }
        };

        Order::where('payment_provider', 'manual_transfer')->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes($settings->expiresMinutes()))
            ->with(['redemption', 'user'])
            ->chunkById(100, fn ($orders) => $expire($orders, 'pending'));

        // Finance asked for more information and the student never answered.
        $askedBefore = now()->subDays((int) config('payments.manual_transfer.needs_information_expires_days'));
        Order::where('payment_provider', 'manual_transfer')->where('status', 'needs_information')
            ->whereHas('manualPaymentSubmissions', fn (Builder $query) => $query->where('status', 'needs_information'))
            ->whereDoesntHave('manualPaymentSubmissions', fn (Builder $query) => $query->where('reviewed_at', '>=', $askedBefore))
            ->with(['redemption', 'user'])
            ->chunkById(100, fn ($orders) => $expire($orders, 'needs_information'));

        $this->info("Expired {$expired} manual payment orders.");

        return self::SUCCESS;
    }
}
