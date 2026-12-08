<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'course_id', 'first_granted_at', 'confirmed_at', 'expires_at', 'revoked_at', 'revoked_reason'])]
class OfflineAccessGrant extends Model
{
    public const REASON_ACCESS_ENDED = 'access_ended';

    public const REASON_COURSE_ARCHIVED = 'course_archived';

    public const REASON_OFFLINE_DISABLED = 'offline_disabled';

    public const REASON_ACCOUNT_INACTIVE = 'account_inactive';

    protected function casts(): array
    {
        return ['first_granted_at' => 'datetime', 'confirmed_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** For the admin portal: the server's view. The phone deletes its copies at its next check. */
    public function statusLabel(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'أُلغي: '.match ($this->revoked_reason) {
                self::REASON_COURSE_ARCHIVED => 'الدورة لم تعد متاحة',
                self::REASON_OFFLINE_DISABLED => 'أُوقف التنزيل لهذه الدورة',
                self::REASON_ACCOUNT_INACTIVE => 'الحساب غير نشط',
                default => 'انتهى وصول الطالب',
            },
            $this->expires_at->isPast() => 'مقفل حتى يتصل الهاتف بالإنترنت',
            default => 'متاح دون اتصال',
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
