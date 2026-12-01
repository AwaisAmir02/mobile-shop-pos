<?php

namespace App\ReportQueries;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\TableExportService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Bookings and walk-ins in a period, by how they ended and by the staff member
 * booked: how many were served, how many never came (no-shows) and how many
 * were called off. The no-show rate is out of the appointments that are over
 * (served, no-show or cancelled); ones still booked or waiting aren't counted
 * against anyone yet.
 */
class AppointmentReport
{
    /** @var Collection<int, Appointment>|null */
    protected ?Collection $cache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
    ) {}

    /** @return Collection<int, Appointment> */
    protected function appointments(): Collection
    {
        return $this->cache ??= Appointment::query()
            ->with('employee')
            ->when($this->from, fn ($q) => $q->whereDate('appointment_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('appointment_date', '<=', $this->to))
            ->get();
    }

    /** @param Collection<int, Appointment> $appointments */
    protected static function summarise(Collection $appointments): array
    {
        $count = fn (AppointmentStatus $status) => $appointments->filter(fn (Appointment $a) => $a->status === $status)->count();
        $completed = $count(AppointmentStatus::Completed);
        $noShow = $count(AppointmentStatus::NoShow);
        $cancelled = $count(AppointmentStatus::Cancelled);
        $over = $completed + $noShow + $cancelled;

        return [
            'total' => $appointments->count(),
            'walkIns' => $appointments->filter(fn (Appointment $a) => $a->walk_in)->count(),
            'completed' => $completed,
            'noShow' => $noShow,
            'cancelled' => $cancelled,
            'open' => $appointments->count() - $over,
            'noShowRate' => $over > 0 ? round($noShow / $over * 100, 1) : null,
        ];
    }

    /** @return array{total: int, walkIns: int, completed: int, noShow: int, cancelled: int, open: int, noShowRate: ?float} */
    public function totals(): array
    {
        return self::summarise($this->appointments());
    }

    /** @return list<array{name: string, total: int, walkIns: int, completed: int, noShow: int, cancelled: int, open: int, noShowRate: ?float}> busiest first */
    public function byStaff(): array
    {
        return $this->appointments()
            ->groupBy(fn (Appointment $a) => $a->employee?->name ?? 'Anyone')
            ->map(fn (Collection $rows, string $name) => ['name' => $name, ...self::summarise($rows)])
            ->sortBy([['total', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Date range: {$from} – {$to}";
    }

    public function tableHeaders(): array
    {
        return ['Staff', 'Appointments', 'Walk-ins', 'Served', 'No-shows', 'Cancelled', 'Still open', 'No-show rate'];
    }

    public function tableRows(bool $forExcel): array
    {
        return array_map(fn (array $row) => [
            TableExportService::sanitizeCell($row['name']),
            ...array_map(fn ($v) => $forExcel ? $v : (string) $v, [$row['total'], $row['walkIns'], $row['completed'], $row['noShow'], $row['cancelled'], $row['open']]),
            $row['noShowRate'] === null ? ($forExcel ? '' : '—') : $row['noShowRate'].'%',
        ], $this->byStaff());
    }

    public function columnTypes(): array
    {
        return ['string', 'integer', 'integer', 'integer', 'integer', 'integer', 'integer', 'string'];
    }
}
