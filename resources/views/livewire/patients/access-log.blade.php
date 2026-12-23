<?php

use App\Models\Patient;
use App\Support\AuditTrail;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Who opened, printed, changed or shared one patient's records, and when:
 * the owner's view of the access log (App\Support\AuditTrail). Nothing on
 * it can be changed or removed. Reading the log isn't itself logged.
 */
new #[Layout('layouts.app')] #[Title('Access log')] class extends Component
{
    use WithPagination;

    #[Locked]
    public int $patientId;

    public function mount(Patient $patient): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $this->patientId = $patient->id;
    }

    public function with(): array
    {
        $patient = Patient::findOrFail($this->patientId);

        return ['patient' => $patient, 'lines' => AuditTrail::about($patient)->paginate(50)];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$patient->mr_no.' · every view, print, change and share of their records'">
            {{ $patient->name }}: access log
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('patients.show', $patient) }}" wire:navigate>Patient</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    @if ($lines->isEmpty())
        <x-ui.empty-state title="Nothing logged yet" />
    @else
        <x-ui.table :headers="['When', 'Who', 'What', 'Record', 'From']" data-access-lines>
            @foreach ($lines as $line)
                <tr wire:key="log-{{ $line->id }}">
                    <td class="px-4 py-2 text-sm text-ink-muted">{{ $line->created_at->timezone('Asia/Karachi')->format('d M Y g:i:s A') }}</td>
                    <td class="px-4 py-2 text-sm">{{ $line->actor }}</td>
                    <td class="px-4 py-2 text-sm">{{ $line->action->label() }}{{ $line->detail ? ' · '.$line->detail : '' }}</td>
                    <td class="px-4 py-2 text-sm text-ink-muted">{{ $line->subject_type->label() }}</td>
                    <td class="px-4 py-2 text-xs text-ink-faint">{{ $line->ip ?? '—' }}</td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $lines->links() }}</div>
    @endif
</div>
