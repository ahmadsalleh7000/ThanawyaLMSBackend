<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Announcement;
use App\Models\NotificationPreference;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AnnouncementDeliveryService;
use App\Services\FcmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function configureFcm(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['project_id' => 'tibyan-test', 'client_email' => 'push@tibyan-test.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']));
        config(['services.fcm.credentials' => $path]);
    }

    private function signedInDevice(string $token = 'device-token-1', string $locale = 'ar'): array
    {
        $student = User::factory()->create(['role' => 'student']);
        $bearer = $student->createToken('tebyan-mobile')->plainTextToken;
        $this->withToken($bearer)->postJson('/api/me/push-devices', ['token' => $token, 'platform' => 'android', 'locale' => $locale])->assertCreated();

        return [$student, $bearer];
    }

    public function test_device_registration_is_tied_to_the_session_token_and_moves_between_accounts(): void
    {
        [$first] = $this->signedInDevice();
        $this->assertDatabaseHas('push_devices', ['user_id' => $first->id, 'token' => 'device-token-1']);

        // Same phone, different account: the registration follows the new user.
        $this->app['auth']->forgetGuards();
        [$second] = $this->signedInDevice();
        $this->assertSame(1, PushDevice::count());
        $this->assertSame($second->id, PushDevice::first()->user_id);

        // Revoking the session token (logout / sign out other devices) removes the device.
        $second->tokens()->delete();
        $this->assertSame(0, PushDevice::count());
    }

    public function test_device_can_be_unregistered_only_by_its_owner_and_input_is_validated(): void
    {
        [$owner, $bearer] = $this->signedInDevice();
        $this->app['auth']->forgetGuards();
        $other = User::factory()->create(['role' => 'student']);
        $this->withToken($other->createToken('x')->plainTextToken)->deleteJson('/api/me/push-devices', ['token' => 'device-token-1'])->assertOk();
        $this->assertSame(1, PushDevice::count());

        $this->app['auth']->forgetGuards();
        $this->withToken($bearer)->postJson('/api/me/push-devices', ['token' => 'x', 'platform' => 'web'])->assertUnprocessable();
        $this->withToken($bearer)->deleteJson('/api/me/push-devices', ['token' => 'device-token-1'])->assertOk();
        $this->assertSame(0, PushDevice::count());
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->postJson('/api/me/push-devices', ['token' => 'x', 'platform' => 'android'])->assertUnauthorized();
    }

    public function test_new_notifications_queue_a_push_per_device_only_when_fcm_is_configured(): void
    {
        Queue::fake();
        [$student] = $this->signedInDevice();
        $student->userNotifications()->create(['type' => 'test', 'title' => 'Hi', 'title_ar' => 'أهلًا', 'message' => 'm', 'message_ar' => 'ر']);
        Queue::assertNothingPushed();

        $this->configureFcm();
        $notification = $student->userNotifications()->create(['type' => 'test', 'title' => 'Hi', 'title_ar' => 'أهلًا', 'message' => 'm', 'message_ar' => 'ر']);
        Queue::assertPushed(SendPushNotification::class, fn ($job) => $job->notificationId === $notification->id);
    }

    public function test_announcements_fan_out_to_registered_devices(): void
    {
        Queue::fake();
        $this->configureFcm();
        [$student] = $this->signedInDevice();
        $announcement = Announcement::create(['title' => 'News', 'title_ar' => 'خبر', 'message' => 'Body', 'message_ar' => 'نص', 'target_type' => 'students', 'status' => 'scheduled']);

        app(AnnouncementDeliveryService::class)->deliver($announcement);

        $notification = UserNotification::where('user_id', $student->id)->firstOrFail();
        Queue::assertPushed(SendPushNotification::class, fn ($job) => $job->notificationId === $notification->id);
    }

    public function test_job_sends_localized_message_and_prunes_unregistered_tokens(): void
    {
        Queue::fake();
        $this->configureFcm();
        [$student] = $this->signedInDevice();
        $notification = $student->userNotifications()->create(['type' => 'payment_approved', 'title' => 'Approved', 'title_ar' => 'تمت الموافقة', 'message' => 'Welcome', 'message_ar' => 'مرحبًا']);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'oauth-token', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::sequence()->push(['name' => 'ok'])->push(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);

        $job = new SendPushNotification($notification->id, PushDevice::first()->id);
        $job->handle(app(FcmClient::class));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'projects/tibyan-test/messages:send')
            && $request->hasHeader('Authorization', 'Bearer oauth-token')
            && $request['message']['notification'] === ['title' => 'تمت الموافقة', 'body' => 'مرحبًا']
            && $request['message']['data'] === ['notificationId' => (string) $notification->id, 'type' => 'payment_approved']);
        $this->assertSame(1, PushDevice::count());

        $job->handle(app(FcmClient::class));
        $this->assertSame(0, PushDevice::count());
    }

    public function test_job_skips_read_items_and_quiet_hours_and_retries_server_errors(): void
    {
        Queue::fake();
        $this->configureFcm();
        [$student] = $this->signedInDevice();
        $device = PushDevice::first();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'oauth-token']),
            'fcm.googleapis.com/*' => Http::response([], 503),
        ]);

        $read = $student->userNotifications()->create(['type' => 't', 'title' => 'A', 'title_ar' => 'أ', 'message' => 'm', 'message_ar' => 'ر', 'read_at' => now()]);
        (new SendPushNotification($read->id, $device->id))->handle(app(FcmClient::class));

        $this->travelTo(now('Africa/Cairo')->setTime(23, 0));
        NotificationPreference::create(['user_id' => $student->id, 'quiet_hours_enabled' => true, 'quiet_hours_start' => '22:00', 'quiet_hours_end' => '07:00', 'timezone' => 'Africa/Cairo']);
        $quiet = $student->userNotifications()->create(['type' => 't', 'title' => 'B', 'title_ar' => 'ب', 'message' => 'm', 'message_ar' => 'ر']);
        (new SendPushNotification($quiet->id, $device->id))->handle(app(FcmClient::class));
        Http::assertNothingSent();

        $this->travelTo(now('Africa/Cairo')->setTime(12, 0));
        $this->expectException(\RuntimeException::class);
        (new SendPushNotification($quiet->id, $device->id))->handle(app(FcmClient::class));
    }
}
