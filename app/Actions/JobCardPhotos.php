<?php

namespace App\Actions;

use App\Enums\JobPhotoStage;
use App\Models\JobCard;
use App\Models\JobCardPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Photos kept with a job card: the unit as it came in, as it went out, and any
 * damage found (proof against "it wasn't like this"). Images only, on the
 * deliverables disk in the shop's own folder, like inspection files: out of
 * the nightly backup, and removed when the shop is deleted.
 */
final class JobCardPhotos
{
    public const MAX_PHOTOS = 30;

    public const MAX_KB = 10240;

    public const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function attach(JobCard $job, UploadedFile $file, JobPhotoStage $stage, ?string $caption, ?int $userId): JobCardPhoto
    {
        $size = (int) $file->getSize();
        if (! in_array($file->getMimeType(), self::MIMES, true)) {
            throw ValidationException::withMessages(['photo' => 'Add a photo (JPG, PNG or WebP).']);
        }
        if ($size <= 0 || $size > self::MAX_KB * 1024) {
            throw ValidationException::withMessages(['photo' => 'A photo can be up to '.(self::MAX_KB / 1024).' MB.']);
        }
        if ($job->photos()->count() >= self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photo' => 'A job card keeps up to '.self::MAX_PHOTOS.' photos.']);
        }

        $extension = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = $file->storeAs($job->shop_id.'/job-cards/'.$job->id, Str::random(40).'.'.$extension, ['disk' => config('deliverables.disk')]);
        if ($path === false) {
            throw ValidationException::withMessages(['photo' => 'The photo couldn\'t be saved. Try again.']);
        }

        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $file->getClientOriginalName()));
        $caption = trim((string) $caption);

        try {
            return DB::transaction(fn () => $job->photos()->create([
                'shop_id' => $job->shop_id, 'stage' => $stage, 'path' => $path, 'file_name' => mb_substr($name !== '' ? $name : 'photo', -200),
                'file_size' => $size, 'caption' => $caption !== '' ? mb_substr($caption, 0, 150) : null, 'user_id' => $userId,
            ]));
        } catch (Throwable $e) {
            Storage::disk(config('deliverables.disk'))->delete($path);

            throw $e;
        }
    }

    public static function remove(JobCardPhoto $photo): void
    {
        Storage::disk(config('deliverables.disk'))->delete($photo->path);
        $photo->delete();
    }

    /** The image itself, shown in the page; private to the shop's signed-in users. */
    public static function response(JobCardPhoto $photo): Response
    {
        $disk = Storage::disk(config('deliverables.disk'));
        abort_unless($disk->exists($photo->path), 404);

        return $disk->response($photo->path, $photo->file_name, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }
}
