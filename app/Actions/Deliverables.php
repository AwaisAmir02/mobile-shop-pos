<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\DeliverableStatus;
use App\Enums\ProjectStatus;
use App\Mail\DeliverableFilesExpiringMail;
use App\Models\ClientLogin;
use App\Models\Deliverable;
use App\Models\DeliverableVersion;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Shop;
use App\Support\ShopOwnerEmail;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What an agency hands over on a project (CompanyTool::Deliverables): files
 * and links, in versions, each approved by the client or sent back with what
 * to change. The client answers in the client portal (client_login_id says
 * which login), or staff write down what they said (decided_by).
 *
 * A project can be set to need the client's approval before a milestone is
 * billed (off by default). Such a milestone is ready to bill once every
 * deliverable on it is approved, or, if it has none, once it is approved
 * itself (isReady). Billing stays a click: approval only allows it.
 *
 * Files sit on their own disk (config/deliverables.php), count towards the
 * plan's storage (PlanCounters), and are removed twelve months after the
 * project closes, at least thirty days after the owner was told. What was
 * handed over, by whom, and what the client said all stay.
 */
class Deliverables
{
    /** Adds a deliverable with its first version: $file, or else $url. */
    public static function add(Project $project, mixed $milestoneId, string $title, ?UploadedFile $file, ?string $url, ?string $note, ?int $userId): Deliverable
    {
        $title = mb_substr(trim($title), 0, 150);

        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Name what you are handing over.']);
        }

        return self::withSource($project, $file, $url, function (array $source) use ($project, $milestoneId, $title, $note, $userId) {
            self::lockActive($project->id);
            $milestone = filled($milestoneId)
                ? ProjectMilestone::withoutGlobalScopes()->where('project_id', $project->id)->find((int) $milestoneId) ?? throw ValidationException::withMessages(['milestoneId' => 'Choose one of the project\'s milestones.'])
                : null;

            $deliverable = Deliverable::create([
                'shop_id' => $project->shop_id, 'project_id' => $project->id, 'project_milestone_id' => $milestone?->id,
                'title' => $title, 'status' => DeliverableStatus::Waiting, 'user_id' => $userId,
            ]);
            self::version($deliverable, 1, $source, $note, $userId);

            return $deliverable;
        });
    }

    /** A new version: the client's answer to the one before stays with that one, and this one waits for its own. */
    public static function addVersion(Deliverable $deliverable, ?UploadedFile $file, ?string $url, ?string $note, ?int $userId): DeliverableVersion
    {
        return self::withSource($deliverable->project()->withoutGlobalScopes()->firstOrFail(), $file, $url, function (array $source) use ($deliverable, $note, $userId) {
            $deliverable = self::lock($deliverable);
            $version = self::version($deliverable, (int) $deliverable->versions()->max('number') + 1, $source, $note, $userId);
            $deliverable->update(['status' => DeliverableStatus::Waiting]);

            return $version;
        });
    }

    /** The client approved the latest version. $clientName is who said so. */
    public static function approve(Deliverable $deliverable, int $versionId, string $clientName, ?int $userId, ?ClientLogin $login = null, ?string $comment = null): void
    {
        self::decide($deliverable, $versionId, DeliverableStatus::Approved, $clientName, filled($comment) ? mb_substr(trim($comment), 0, 2000) : null, $userId, $login);
    }

    /** The client wants something changed in the latest version. */
    public static function requestChanges(Deliverable $deliverable, int $versionId, string $clientName, string $feedback, ?int $userId, ?ClientLogin $login = null): void
    {
        $feedback = mb_substr(trim($feedback), 0, 2000);

        if ($feedback === '') {
            throw ValidationException::withMessages(['feedback' => 'Write what the client wants changed.']);
        }

        self::decide($deliverable, $versionId, DeliverableStatus::ChangesRequested, $clientName, $feedback, $userId, $login);
    }

    /** $versionId is the version the answer is about: a newer one added meanwhile hasn't been answered. */
    protected static function decide(Deliverable $deliverable, int $versionId, DeliverableStatus $decision, string $clientName, ?string $feedback, ?int $userId, ?ClientLogin $login): void
    {
        $clientName = self::clientName($clientName);

        DB::transaction(function () use ($deliverable, $versionId, $decision, $clientName, $feedback, $userId, $login) {
            $deliverable = self::lock($deliverable);
            $latest = $deliverable->versions()->firstOrFail();

            if ($latest->id !== $versionId) {
                throw ValidationException::withMessages(['deliverable' => 'A newer version was added. Open it again.']);
            }

            if ($deliverable->status !== DeliverableStatus::Waiting) {
                throw ValidationException::withMessages(['deliverable' => $deliverable->isApproved() ? 'This version is already approved.' : 'Changes were already asked for on this version. Add a new one.']);
            }

            $latest->update(['decision' => $decision, 'decided_name' => $clientName, 'decided_at' => now(), 'decided_by' => $userId, 'client_login_id' => $login?->id, 'feedback' => $feedback]);
            $deliverable->update(['status' => $decision]);
        });
    }

    /** Taken off the project with its files. One the client ever approved stays, as the record of it. */
    public static function remove(Deliverable $deliverable): void
    {
        DB::transaction(function () use ($deliverable) {
            $deliverable = self::lock($deliverable);
            $versions = $deliverable->versions()->get();

            if ($versions->contains(fn (DeliverableVersion $v) => $v->decision === DeliverableStatus::Approved)) {
                throw ValidationException::withMessages(['deliverable' => 'The client approved this, so it stays on the project.']);
            }

            $paths = $versions->pluck('path')->filter()->values()->all();
            $deliverable->delete();
            DB::afterCommit(fn () => self::deleteFiles($paths));
        });
    }

    /** Frees the space an older version's file takes. The latest version keeps its file. */
    public static function removeOldFile(DeliverableVersion $version): void
    {
        DB::transaction(function () use ($version) {
            $deliverable = self::lock($version->deliverable()->withoutGlobalScopes()->firstOrFail());
            $version = $deliverable->versions()->whereKey($version->id)->firstOrFail();

            if ($version->number === (int) $deliverable->versions()->max('number')) {
                throw ValidationException::withMessages(['deliverable' => 'The latest version keeps its file. Add a newer one first.']);
            }

            self::dropFile($version);
        });
    }

    // Approval before billing.

    /** Whether this project's milestones wait for the client. Only while the shop has the tool to approve them with. */
    public static function needsApproval(Project $project): bool
    {
        return $project->client_approval_required && (bool) Shop::find($project->shop_id)?->usesTool(CompanyTool::Deliverables);
    }

    public static function setApprovalRequired(Project $project, bool $required): void
    {
        DB::transaction(fn () => self::lockActive($project->id)->update(['client_approval_required' => $required]));
    }

    /** Every deliverable on it approved, or, with none, the milestone itself. Reads $milestone->deliverables. */
    public static function isReady(ProjectMilestone $milestone): bool
    {
        return $milestone->deliverables->isEmpty() ? $milestone->approved_at !== null : $milestone->deliverables->every(fn (Deliverable $d) => $d->isApproved());
    }

    /** The client approved a milestone that has nothing on it to approve (a meeting, a launch). */
    public static function approveMilestone(ProjectMilestone $milestone, string $clientName, ?int $userId, ?ClientLogin $login = null): void
    {
        $clientName = self::clientName($clientName);

        DB::transaction(function () use ($milestone, $clientName, $userId, $login) {
            self::lockActive($milestone->project_id);
            $milestone = ProjectMilestone::withoutGlobalScopes()->with('deliverables')->whereKey($milestone->id)->lockForUpdate()->firstOrFail();

            if ($milestone->deliverables->isNotEmpty()) {
                throw ValidationException::withMessages(['milestone' => 'Approve what was handed over on this milestone instead.']);
            }

            if ($milestone->approved_at === null) {
                $milestone->update(['approved_at' => now(), 'approved_name' => $clientName, 'approved_by' => $userId, 'client_login_id' => $login?->id]);
            }
        });
    }

    // Keeping files twelve months after a project closes.

    /** The day a closed project's files go (from that day on), or null while it is open. */
    public static function filesKeptUntil(Project $project): ?CarbonInterface
    {
        $closed = $project->completed_at ?? $project->cancelled_at;

        if ($closed === null || $project->isActive()) {
            return null;
        }

        $until = $closed->copy()->addMonthsNoOverflow((int) config('deliverables.keep_months'));
        // Never sooner than the warning allows, even if the warning went out late.
        $warned = ($project->files_warned_at ?? now())->copy()->addDays((int) config('deliverables.warn_days'));

        return $until->max($warned);
    }

    /** Emails each owner about the closed projects whose files go within the warning time. Returns how many projects. */
    public static function warnAboutOldFiles(): int
    {
        $warned = 0;
        $projects = self::closedBefore(now()->subMonthsNoOverflow((int) config('deliverables.keep_months'))->addDays((int) config('deliverables.warn_days')))
            ->whereNull('files_warned_at')->orderBy('id')->get();

        foreach ($projects->groupBy('shop_id') as $shopId => $group) {
            $shop = Shop::find($shopId);
            $email = $shop !== null ? ShopOwnerEmail::for($shop) : null;
            $rows = $group->map(function (Project $project) {
                $project->files_warned_at = now();

                return [
                    'name' => $project->reference().' · '.$project->name,
                    'files' => self::stored($project)->count(),
                    'on' => self::filesKeptUntil($project)->copy()->timezone('Asia/Karachi')->format('d M Y'),
                ];
            })->values()->all();

            try {
                if ($email !== null) {
                    Mail::to($email)->queue(new DeliverableFilesExpiringMail($shop, $rows));
                }
            } catch (\Throwable $e) {
                // Not told, so not counted as told: tried again tomorrow.
                Log::warning('Project files email could not be queued.', ['shop' => $shopId, 'error' => $e->getMessage()]);

                continue;
            }

            // With no email address the notice on the project page is the warning.
            $group->each(fn (Project $project) => $project->save());
            $warned += $group->count();
        }

        return $warned;
    }

    /** Removes the files whose time is up. Returns how many. */
    public static function removeOldFiles(): int
    {
        $removed = 0;
        $projects = self::closedBefore(now()->subMonthsNoOverflow((int) config('deliverables.keep_months')))
            ->where('files_warned_at', '<=', now()->subDays((int) config('deliverables.warn_days')))->orderBy('id')->get();

        foreach ($projects as $project) {
            foreach (self::stored($project)->get() as $version) {
                self::dropFile($version);
                $removed++;
            }
        }

        return $removed;
    }

    /** Closed projects that still hold a file, closed at or before $when. */
    protected static function closedBefore(CarbonInterface $when): Builder
    {
        return Project::withoutGlobalScopes()
            ->where('status', '!=', ProjectStatus::Active->value)
            ->whereRaw('coalesce(completed_at, cancelled_at) <= ?', [$when->toDateTimeString()])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('deliverable_versions')
                ->join('deliverables', 'deliverables.id', '=', 'deliverable_versions.deliverable_id')
                ->whereColumn('deliverables.project_id', 'projects.id')->whereNotNull('deliverable_versions.path'));
    }

    /** The versions on a project whose file is still there. */
    public static function stored(Project $project): Builder
    {
        return DeliverableVersion::withoutGlobalScopes()->whereNotNull('path')
            ->whereIn('deliverable_id', Deliverable::withoutGlobalScopes()->where('project_id', $project->id)->select('id'));
    }

    protected static function dropFile(DeliverableVersion $version): void
    {
        if ($version->path === null) {
            return;
        }

        $path = $version->path;
        $version->update(['path' => null, 'file_size' => 0, 'file_removed_at' => now()]);
        DB::afterCommit(fn () => self::deleteFiles([$path]));
    }

    /** A file that can't be deleted is only left behind: the record of it is already right. */
    protected static function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                Storage::disk(config('deliverables.disk'))->delete($path);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Checks and stores what is handed over, then saves it with $save in one
     * transaction; if that fails (the plan's storage is full), the file goes
     * again.
     *
     * @template T
     *
     * @param  \Closure(array): T  $save
     * @return T
     */
    protected static function withSource(Project $project, ?UploadedFile $file, ?string $url, \Closure $save): mixed
    {
        if ($file === null) {
            $url = trim((string) $url);

            // Web addresses only: it is opened by staff and by the client.
            if (! preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false || strlen($url) > 2000) {
                throw ValidationException::withMessages(['url' => 'Paste a full link, starting with https://.']);
            }

            return DB::transaction(fn () => $save(['url' => $url]));
        }

        $size = (int) $file->getSize();

        if ($size <= 0 || $size > config('deliverables.max_mb') * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'A file can be up to '.config('deliverables.max_mb').' MB. Share a bigger one as a link.']);
        }

        $path = $file->storeAs($project->shop_id.'/'.$project->id, Str::random(40), ['disk' => config('deliverables.disk')]);

        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'The file couldn\'t be saved. Try again.']);
        }

        // The name it is downloaded under: the client's own, without folders or control characters.
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $file->getClientOriginalName()));
        $extension = mb_substr(pathinfo($name, PATHINFO_EXTENSION), 0, 20);
        $name = mb_strlen($name) > 200 ? mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 170).($extension !== '' ? '.'.$extension : '') : $name;

        try {
            return DB::transaction(fn () => $save(['path' => $path, 'file_name' => $name !== '' ? $name : 'file', 'file_size' => $size]));
        } catch (\Throwable $e) {
            self::deleteFiles([$path]);

            throw $e;
        }
    }

    protected static function version(Deliverable $deliverable, int $number, array $source, ?string $note, ?int $userId): DeliverableVersion
    {
        return $deliverable->versions()->create($source + ['shop_id' => $deliverable->shop_id, 'number' => $number, 'note' => filled($note) ? mb_substr(trim($note), 0, 1000) : null, 'user_id' => $userId]);
    }

    protected static function clientName(string $name): string
    {
        $name = mb_substr(trim($name), 0, 120);

        return $name !== '' ? $name : throw ValidationException::withMessages(['clientName' => 'Say who answered for the client.']);
    }

    /** The deliverable, with its project held open so billing and approving can't cross. */
    protected static function lock(Deliverable $deliverable): Deliverable
    {
        self::lockActive($deliverable->project_id);

        return Deliverable::withoutGlobalScopes()->whereKey($deliverable->id)->lockForUpdate()->firstOrFail();
    }

    protected static function lockActive(int $projectId): Project
    {
        $project = Project::withoutGlobalScopes()->whereKey($projectId)->lockForUpdate()->firstOrFail();

        if (! $project->isActive()) {
            throw ValidationException::withMessages(['deliverable' => 'This project is '.mb_strtolower($project->status->label()).', so nothing on it changes.']);
        }

        return $project;
    }
}
