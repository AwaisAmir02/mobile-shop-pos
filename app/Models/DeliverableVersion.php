<?php

namespace App\Models;

use App\Enums\DeliverableStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One version of a deliverable: a stored file (path, on the disk in
 * config/deliverables.php) or a link (url), and what the client said about
 * it. A file removed since leaves its row, with file_removed_at set and
 * file_size 0, so it stops counting towards the plan's storage.
 */
class DeliverableVersion extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'deliverable_id', 'number', 'path', 'file_name', 'file_size', 'url', 'note', 'user_id', 'file_removed_at',
        'decision', 'decided_name', 'decided_at', 'decided_by', 'client_login_id', 'feedback',
    ];

    protected $attributes = ['file_size' => 0];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['decision' => DeliverableStatus::class, 'decided_at' => 'datetime', 'file_removed_at' => 'datetime', 'file_size' => 'integer', 'number' => 'integer'];
    }

    public function deliverable(): BelongsTo
    {
        return $this->belongsTo(Deliverable::class);
    }

    /** Who added it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The staff login that recorded the client's answer. */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isLink(): bool
    {
        return $this->url !== null;
    }

    public function hasFile(): bool
    {
        return $this->path !== null;
    }

    /** Always a download, never opened in the browser: it can be any kind of file. */
    public function download(): StreamedResponse
    {
        $disk = Storage::disk(config('deliverables.disk'));
        abort_unless($this->path !== null && $disk->exists($this->path), 404);

        return $disk->download($this->path, $this->file_name, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** "logo.zip", or a link's site: "figma.com". */
    public function label(): string
    {
        return $this->isLink() ? (string) preg_replace('/^www\./', '', (string) parse_url($this->url, PHP_URL_HOST)) : (string) $this->file_name;
    }
}
