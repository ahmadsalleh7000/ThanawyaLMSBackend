<?php

namespace App\Jobs;

use App\Models\PushDevice;
use App\Models\UserNotification;
use App\Services\FcmClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendPushNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public function __construct(public readonly int $notificationId, public readonly int $deviceId) {}

    public function handle(FcmClient $fcm): void
    {
        $notification = UserNotification::with('user.notificationPreference')->find($this->notificationId);
        $device = PushDevice::find($this->deviceId);
        // Device signed out, re-assigned to another account, or the item was already read.
        if (! $notification || ! $device || $device->user_id !== $notification->user_id || $notification->read_at) {
            return;
        }
        // Quiet hours suppress the alert only; the item stays in the in-app feed.
        if ($notification->user->notificationPreference?->isQuietAt(now())) {
            return;
        }

        $arabic = $device->locale === 'ar';
        $title = ($arabic ? $notification->title_ar : $notification->title) ?: ($notification->title_ar ?: $notification->title);
        $body = ($arabic ? $notification->message_ar : $notification->message) ?: ($notification->message_ar ?: $notification->message);

        $result = $fcm->send([
            'token' => $device->token,
            'notification' => array_filter(['title' => $title, 'body' => $body ? mb_substr($body, 0, 500) : null]),
            // FCM data values must be strings.
            'data' => ['notificationId' => (string) $notification->id, 'type' => (string) $notification->type],
            'android' => ['priority' => 'high', 'notification' => ['channel_id' => 'tibyan_general']],
            'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
        ]);

        if ($result === FcmClient::UNREGISTERED) {
            $device->delete();
        } elseif ($result === FcmClient::REJECTED) {
            Log::warning('FCM rejected a push message.', ['notification_id' => $notification->id, 'device_id' => $device->id]);
        }
    }
}
