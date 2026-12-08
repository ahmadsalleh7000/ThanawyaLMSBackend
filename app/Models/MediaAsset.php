<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['lesson_id', 'media_library_item_id', 'kind', 'position', 'status', 'available_from', 'available_until', 'disk', 'path', 'original_name', 'mime_type', 'size_bytes'])]
class MediaAsset extends Model
{
    protected function casts(): array
    {
        return ['available_from' => 'datetime', 'available_until' => 'datetime'];
    }

    /** Published, inside its dates, and its library file is ready. Load libraryItem first for lists. */
    public function isAvailable(): bool
    {
        return $this->status === 'published'
            && ! $this->available_from?->isFuture()
            && ! $this->available_until?->isPast()
            && (! $this->libraryItem || ($this->libraryItem->processing_status === 'ready' && ! $this->libraryItem->archived_at));
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }

    public function libraryItem()
    {
        return $this->belongsTo(MediaLibraryItem::class, 'media_library_item_id');
    }
}
