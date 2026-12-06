<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Models\Announcement;
use App\Models\PushDevice;
use App\Models\UserNotification;

/** Fans in-app notifications out to the recipient's registered mobile devices. */
class PushNotificationService
{
    public function __construct(private readonly FcmClient $fcm) {}

    public function queueFor(UserNotification $notification): void
    {
        if (! $this->fcm->configured()) {
            return;
        }
        PushDevice::where('user_id', $notification->user_id)->pluck('id')
            ->each(fn (int $deviceId) => SendPushNotification::dispatch($notification->id, $deviceId)->afterCommit());
    }

    /** Announcements are bulk-inserted without model events. */
    public function queueForAnnouncement(Announcement $announcement): void
    {
        if (! $this->fcm->configured()) {
            return;
        }
        UserNotification::query()->where('announcement_id', $announcement->id)
            ->join('push_devices', 'push_devices.user_id', '=', 'user_notifications.user_id')
            ->select(['user_notifications.id as notification_id', 'push_devices.id as device_id'])
            ->orderBy('push_devices.id')
            ->chunk(500, fn ($rows) => $rows->each(fn ($row) => SendPushNotification::dispatch($row->notification_id, $row->device_id)->afterCommit()));
    }
}
