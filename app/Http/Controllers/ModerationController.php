<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPublication;
use App\Models\AuditLog;
use App\Models\Menfess;
use App\Models\PublicationJob;
use App\Services\PublicationEligibilityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class ModerationController extends Controller
{
    private const ALLOWED_ATTACHMENT_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function index(): View
    {
        return view('admin.moderation', [
            'menfesses' => Menfess::with(['category', 'attachments'])->where('status', 'moderation_pending')->oldest('submitted_at')->paginate(20),
        ]);
    }

    public function approve(Menfess $menfess): RedirectResponse
    {
        $statusBefore = $menfess->status;
        Log::info('Admin moderation approval started.', [
            'menfess_id' => $menfess->id,
            'moderator_id' => auth()->id(),
            'status_before' => $statusBefore,
            'platforms' => $menfess->platforms,
            'has_attachments' => $menfess->attachments()->exists(),
        ]);

        try {
            $result = DB::transaction(function () use ($menfess): array {
                $locked = Menfess::with('attachments')->whereKey($menfess->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== 'moderation_pending') {
                    return ['already_processed' => true, 'current_status' => $locked->status, 'publication_ids' => []];
                }

                $this->validateAttachments($locked);

                $locked->update([
                    'status' => 'approved',
                    'reviewed_at' => now(),
                    'reviewed_by' => auth()->id(),
                ]);

                $publicationIds = app(PublicationEligibilityService::class)->reserveForMenfess($locked);
                $locked->moderationActions()->create([
                    'moderator_id' => auth()->id(),
                    'action' => 'approved',
                ]);
                AuditLog::create([
                    'actor_id' => auth()->id(),
                    'action' => 'menfess.approved',
                    'subject_type' => Menfess::class,
                    'subject_id' => $locked->id,
                ]);

                return ['already_processed' => false, 'current_status' => 'approved', 'publication_ids' => $publicationIds];
            });
        } catch (ValidationException $exception) {
            Log::warning('Admin moderation approval rejected by validation.', [
                'menfess_id' => $menfess->id,
                'moderator_id' => auth()->id(),
                'status_before' => $statusBefore,
                'status_after' => $menfess->fresh()?->status,
                'errors' => $exception->errors(),
            ]);

            $message = collect($exception->errors())->flatten()->implode(' ');

            return back()
                ->withErrors($exception->errors())
                ->with('error', $message !== '' ? $message : 'Validasi persetujuan menfess gagal.');
        } catch (Throwable $exception) {
            Log::error('Admin moderation approval failed unexpectedly.', [
                'menfess_id' => $menfess->id,
                'moderator_id' => auth()->id(),
                'status_before' => $statusBefore,
                'status_after' => $menfess->fresh()?->status,
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return back()->with('error', 'Gagal memproses persetujuan menfess: '.mb_substr($exception->getMessage(), 0, 300));
        }

        if ($result['already_processed']) {
            Log::warning('Admin moderation approval skipped because menfess was already processed.', [
                'menfess_id' => $menfess->id,
                'moderator_id' => auth()->id(),
                'current_status' => $result['current_status'],
            ]);

            return back()->with('error', 'Kiriman ini sudah diproses sebelumnya (status: '.$result['current_status'].'). Tidak terjadi publikasi ganda.');
        }

        foreach ($result['publication_ids'] as $publicationId) {
            ProcessPublication::dispatch($publicationId)->afterCommit();
        }

        $freshMenfess = Menfess::with('publicationJobs')->find($menfess->id);
        $jobs = $freshMenfess?->publicationJobs ?? collect();

        Log::info('Admin moderation approval finished.', [
            'menfess_id' => $menfess->id,
            'moderator_id' => auth()->id(),
            'status_before' => $statusBefore,
            'status_after' => $freshMenfess?->status,
            'jobs' => $jobs->map(fn (PublicationJob $job): array => [
                'id' => $job->id,
                'platform' => $job->platform,
                'status' => $job->status,
                'external_post_id' => $job->external_post_id,
                'safe_error' => $job->safe_error,
            ])->all(),
        ]);

        $failedJobs = $jobs->filter(fn (PublicationJob $job): bool => in_array($job->status, ['needs_review', 'failed'], true));
        if ($failedJobs->isNotEmpty()) {
            $details = $failedJobs->map(function (PublicationJob $job): string {
                $reason = $job->safe_error ?: 'Publikasi gagal atau memerlukan peninjauan.';

                return strtoupper($job->platform).': '.$reason;
            })->implode(' | ');

            return back()->with('error', 'Menfess disetujui, namun publikasi gagal — '.$details);
        }

        if ($freshMenfess?->status === 'published') {
            return back()->with('notice', 'Menfess disetujui dan berhasil dipublikasikan.');
        }

        return back()->with('notice', 'Menfess disetujui dan masuk antrean publikasi.');
    }

    public function reject(Request $request, Menfess $menfess): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        DB::transaction(function () use ($menfess, $validated) {
            $locked = Menfess::whereKey($menfess->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'moderation_pending', 409, 'Kiriman ini sudah diproses.');

            $locked->update(['status' => 'rejected', 'rejection_reason' => $validated['reason'], 'reviewed_at' => now(), 'reviewed_by' => auth()->id()]);
            $locked->moderationActions()->create(['moderator_id' => auth()->id(), 'action' => 'rejected', 'reason' => $validated['reason']]);
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'menfess.rejected', 'subject_type' => Menfess::class, 'subject_id' => $locked->id]);
        });

        return back()->with('notice', 'Menfess ditolak. Pengirim dapat melihat alasan penolakan.');
    }

    private function validateAttachments(Menfess $menfess): void
    {
        foreach ($menfess->attachments as $attachment) {
            Log::info('Validating menfess attachment before publication.', [
                'menfess_id' => $menfess->id,
                'attachment_id' => $attachment->id,
                'disk' => $attachment->disk,
                'path' => $attachment->path,
            ]);

            if (! Storage::disk($attachment->disk)->exists($attachment->path)) {
                throw ValidationException::withMessages([
                    'attachment' => 'File gambar lampiran tidak ditemukan di storage ('.$attachment->path.'). Persetujuan dibatalkan.',
                ]);
            }

            $bytes = Storage::disk($attachment->disk)->get($attachment->path);
            if (! is_string($bytes) || $bytes === '') {
                throw ValidationException::withMessages([
                    'attachment' => 'File gambar lampiran kosong atau tidak dapat dibaca. Persetujuan dibatalkan.',
                ]);
            }

            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (! in_array($mime, self::ALLOWED_ATTACHMENT_MIMES, true)) {
                throw ValidationException::withMessages([
                    'attachment' => 'Format file gambar lampiran tidak didukung ('.$mime.'). Persetujuan dibatalkan.',
                ]);
            }
        }
    }
}
