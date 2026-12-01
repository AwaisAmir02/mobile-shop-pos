<?php

namespace App\ReportQueries;

use App\Enums\JobCardStatus;
use App\Models\JobCard;
use App\Services\TableExportService;
use App\Support\BatchExpiry;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Units received in a period and where they stand: still in the workshop,
 * ready, delivered or cancelled, with the parts and labour on each, how
 * many are past the promised date, and how long a delivered job took.
 */
class JobCardReport
{
    /** @var Collection<int, JobCard>|null */
    protected ?Collection $cache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
    ) {}

    /** @return Collection<int, JobCard> newest first */
    public function jobs(): Collection
    {
        return $this->cache ??= JobCard::query()
            ->with(['customer', 'technician', 'lines', 'items'])
            ->when($this->from, fn ($q) => $q->whereDate('received_on', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('received_on', '<=', $this->to))
            ->latest('received_on')
            ->latest('id')
            ->get();
    }

    /** Still in the workshop: not delivered and not cancelled. */
    public static function isOpen(JobCard $job): bool
    {
        return ! in_array($job->status, [JobCardStatus::Delivered, JobCardStatus::Cancelled], true);
    }

    public static function isOverdue(JobCard $job): bool
    {
        return self::isOpen($job) && $job->status !== JobCardStatus::Ready && $job->promised_on !== null && $job->promised_on->toDateString() < BatchExpiry::today();
    }

    /** Days from received to delivered, for a delivered job. */
    public static function turnaroundDays(JobCard $job): ?int
    {
        return $job->status === JobCardStatus::Delivered && $job->delivered_at !== null
            ? (int) Carbon::parse($job->received_on->toDateString())->diffInDays(Carbon::parse($job->delivered_at->copy()->timezone('Asia/Karachi')->toDateString()))
            : null;
    }

    /** @return array{received: int, open: int, ready: int, delivered: int, cancelled: int, overdue: int, parts: float, labour: float, avgDays: ?float} */
    public function totals(): array
    {
        $jobs = $this->jobs();
        $live = $jobs->reject(fn (JobCard $job) => $job->status === JobCardStatus::Cancelled);
        $days = $jobs->map(fn (JobCard $job) => self::turnaroundDays($job))->filter(fn ($d) => $d !== null);

        return [
            'received' => $jobs->count(),
            'open' => $jobs->filter(fn (JobCard $job) => self::isOpen($job) && $job->status !== JobCardStatus::Ready)->count(),
            'ready' => $jobs->filter(fn (JobCard $job) => $job->status === JobCardStatus::Ready)->count(),
            'delivered' => $jobs->filter(fn (JobCard $job) => $job->status === JobCardStatus::Delivered)->count(),
            'cancelled' => $jobs->filter(fn (JobCard $job) => $job->status === JobCardStatus::Cancelled)->count(),
            'overdue' => $jobs->filter(fn (JobCard $job) => self::isOverdue($job))->count(),
            'parts' => round((float) $live->sum(fn (JobCard $job) => $job->partsTotal()), 2),
            'labour' => round((float) $live->sum(fn (JobCard $job) => $job->labourTotal() + (float) $job->visit_charge), 2),
            'avgDays' => $days->isEmpty() ? null : round($days->avg(), 1),
        ];
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Received: {$from} – {$to}";
    }

    public function tableHeaders(): array
    {
        return ['Job', 'Received', 'Customer', 'Units', 'Technician', 'Status', 'Promised', 'Parts', 'Labour', 'Days'];
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->jobs()->map(function (JobCard $job) use ($forExcel) {
            $days = self::turnaroundDays($job);
            $labour = $job->labourTotal() + (float) $job->visit_charge;

            return [
                $job->number(),
                $forExcel ? \App\Exports\TableExport::excelDate($job->received_on) : $job->received_on->format('d M Y'),
                TableExportService::sanitizeCell($job->customer?->name ?? '—'),
                TableExportService::sanitizeCell($job->unitsLabel()),
                TableExportService::sanitizeCell($job->technician?->name ?? '—'),
                $job->status->label().(self::isOverdue($job) ? ' (overdue)' : ''),
                $job->promised_on ? ($forExcel ? \App\Exports\TableExport::excelDate($job->promised_on) : $job->promised_on->format('d M Y')) : ($forExcel ? null : '—'),
                $forExcel ? $job->partsTotal() : 'Rs '.number_format($job->partsTotal(), 2),
                $forExcel ? $labour : 'Rs '.number_format($labour, 2),
                $days === null ? ($forExcel ? null : '—') : ($forExcel ? $days : (string) $days),
            ];
        })->all();
    }

    public function columnTypes(): array
    {
        return ['string', 'date', 'string', 'string', 'string', 'string', 'date', 'currency', 'currency', 'integer'];
    }
}
