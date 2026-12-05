<?php

namespace Database\Seeders;

use App\Models\Lesson;
use App\Models\LessonSection;
use App\Models\MediaLibraryItem;
use App\Models\User;
use App\Services\MediaLibraryService;
use Database\Seeders\Concerns\EnsuresNonProductionSeedEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Sample lesson content for local development: text sections, a video and a lesson PDF
 * (also offered as an attachment), so the lesson page shows every part of a real lesson.
 * Re-runnable: lessons that already have content are left alone.
 */
class LocalLessonContentSeeder extends Seeder
{
    use EnsuresNonProductionSeedEnvironment;

    // CC0 sample clip (MDN); playing it needs an internet connection.
    public const SAMPLE_VIDEO_URL = 'https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4';

    public function run(MediaLibraryService $library): void
    {
        $this->ensureNonProductionSeedEnvironment();
        $admin = User::where('role', User::ROLE_ADMIN)->orderBy('id')->first();
        if (! $admin) {
            $this->command?->warn('No admin account to own the sample files; run LocalDevelopmentSeeder first.');

            return;
        }

        $pdf = $this->samplePdfItem('lesson_pdf', $admin);
        $attachment = $this->samplePdfItem('resource', $admin);
        $seeded = 0;
        Lesson::query()->orderBy('id')->each(function (Lesson $lesson) use ($library, $pdf, $attachment, &$seeded): void {
            if ($lesson->video_url || $lesson->sections()->exists() || $lesson->mediaAssets()->exists()) {
                return;
            }
            foreach ($this->sections($lesson) as $order => $section) {
                $lesson->sections()->create($section + ['sort_order' => $order + 1, 'settings' => LessonSection::DEFAULT_SETTINGS]);
            }
            $pdfAsset = $library->attach($pdf, $lesson);
            $library->attach($attachment, $lesson);
            $lesson->update([
                'video_url' => self::SAMPLE_VIDEO_URL,
                'content_pdf_enabled' => true,
                'content_pdf_media_id' => $pdfAsset->id,
                'content_pdf_title' => 'ملف الدرس: '.$lesson->title,
            ]);
            $seeded++;
        });

        $this->command?->info("Sample content added to {$seeded} lesson(s).");
    }

    /** One stored PDF per kind, registered in the media library like an admin upload. */
    private function samplePdfItem(string $kind, User $admin): MediaLibraryItem
    {
        $path = "media-library/samples/sample-{$kind}.pdf";
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            $disk->put($path, $this->pdf($kind === 'lesson_pdf' ? 'Tibyan - sample lesson PDF' : 'Tibyan - lesson summary sheet'));
        }

        return MediaLibraryItem::firstOrCreate(['disk' => 'local', 'path' => $path], [
            'uploaded_by' => $admin->id, 'kind' => $kind,
            'original_name' => $kind === 'lesson_pdf' ? 'ملف الدرس.pdf' : 'ملخص الدرس.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => $disk->size($path),
            'checksum_sha256' => hash_file('sha256', $disk->path($path)), 'processing_status' => 'ready',
        ]);
    }

    /** @return array<int, array{type: string, title: string, content: array<string, mixed>}> */
    private function sections(Lesson $lesson): array
    {
        return [
            ['type' => 'introduction', 'title' => 'مقدمة', 'content' => [
                'text' => "في درس «{$lesson->title}» نتعرف على الفكرة الأساسية خطوة بخطوة، ثم نطبقها في مثال قصير.",
                'items' => [],
            ]],
            ['type' => 'explanation', 'title' => 'الشرح', 'content' => [
                'text' => 'نبدأ بالمفهوم، ثم نرى كيف يُكتب في بايثون، وأخيراً نجربه بأنفسنا.',
                'items' => ['اقرأ الفكرة بهدوء', 'شاهد الفيديو', 'جرّب المثال وغيّر القيم'],
            ]],
            ['type' => 'code', 'title' => 'مثال عملي', 'content' => [
                'text' => '',
                'items' => [],
                'code_example' => [
                    'problem' => 'اطبع رسالة ترحيب باسم الطالب.',
                    'code' => "name = \"Ahmed\"\nprint(\"Hello, \" + name)",
                    'explanation' => 'نخزن الاسم في متغير، ثم ندمجه مع النص داخل print.',
                    'expected_output' => 'Hello, Ahmed',
                ],
            ]],
            ['type' => 'important_note', 'title' => 'ملاحظة مهمة', 'content' => [
                'text' => 'بايثون تفرّق بين الحروف الكبيرة والصغيرة: Name و name متغيران مختلفان.',
                'items' => [],
            ]],
            ['type' => 'summary', 'title' => 'الخلاصة', 'content' => [
                'text' => 'راجع الفكرة، ثم افتح ملف الدرس واحتفظ بملخصه للمذاكرة.',
                'items' => [],
            ]],
        ];
    }

    /** A minimal valid one-page PDF (Helvetica, ASCII title): enough to open and download. */
    private function pdf(string $title): string
    {
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $title);
        $stream = "BT /F1 24 Tf 72 720 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
