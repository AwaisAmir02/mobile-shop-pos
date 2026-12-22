<?php

namespace App\Actions;

use App\Models\Inspection;
use App\Models\InspectionFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Certificates, photos and test reports kept with an inspection. They sit on
 * the deliverables disk, in the shop's own folder, so they stay out of the
 * nightly backup and go when the shop is deleted; same size limit.
 */
final class InspectionFiles
{
    public const MAX_FILES = 20;

    public static function attach(Inspection $inspection, UploadedFile $file, ?int $userId): InspectionFile
    {
        $size = (int) $file->getSize();

        if ($size <= 0 || $size > config('deliverables.max_mb') * 1024 * 1024) {
            throw ValidationException::withMessages(['upload' => 'A file can be up to '.config('deliverables.max_mb').' MB.']);
        }

        if ($inspection->files()->count() >= self::MAX_FILES) {
            throw ValidationException::withMessages(['upload' => 'An inspection keeps up to '.self::MAX_FILES.' files.']);
        }

        $path = $file->storeAs($inspection->shop_id.'/inspections/'.$inspection->id, Str::random(40), ['disk' => config('deliverables.disk')]);

        if ($path === false) {
            throw ValidationException::withMessages(['upload' => 'The file couldn\'t be saved. Try again.']);
        }

        // Downloaded under its own name, without folders or control characters.
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $file->getClientOriginalName()));
        $name = mb_strlen($name) > 200 ? mb_substr($name, -200) : $name;

        try {
            return DB::transaction(fn () => $inspection->files()->create([
                'shop_id' => $inspection->shop_id, 'path' => $path, 'file_name' => $name !== '' ? $name : 'file', 'file_size' => $size, 'user_id' => $userId,
            ]));
        } catch (\Throwable $e) {
            Storage::disk(config('deliverables.disk'))->delete($path);

            throw $e;
        }
    }

    public static function remove(InspectionFile $file): void
    {
        Storage::disk(config('deliverables.disk'))->delete($file->path);
        $file->delete();
    }

    public static function download(InspectionFile $file): StreamedResponse
    {
        return Storage::disk(config('deliverables.disk'))->download($file->path, $file->file_name);
    }
}
