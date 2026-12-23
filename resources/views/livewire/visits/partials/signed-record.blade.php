{{-- A signed visit (visits.show): read only, each field with its Amend, and the amendments under it. --}}
<x-ui.card class="p-5" data-signed-record>
    <p class="mb-3 text-xs text-ink-faint">Signed {{ $visit->signed_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</p>
    <dl class="space-y-3 text-sm">
        @foreach (['complaint', 'examination', 'diagnosis', 'icd_code', 'advice', 'follow_up_on'] as $field)
            <div class="flex items-start justify-between gap-3">
                <div>
                    <dt class="text-xs text-ink-faint">{{ $labels[$field] }}</dt>
                    <dd class="whitespace-pre-line">
                        @if ($field === 'icd_code')
                            {{ $visit->icd_code ? $visit->icd_code.' · '.$visit->icd_label : '—' }}
                        @elseif ($field === 'follow_up_on')
                            {{ $visit->follow_up_on?->format('d M Y') ?? '—' }}
                        @else
                            {{ $visit->{$field} ?: '—' }}
                        @endif
                    </dd>
                </div>
                <x-ui.button size="sm" variant="ghost" wire:click="openAmend('{{ $field }}')">Amend</x-ui.button>
            </div>
        @endforeach
        <div>
            <dt class="text-xs text-ink-faint">Vitals</dt>
            <dd>{{ implode(' · ', array_filter([$visit->bloodPressure() ? 'BP '.$visit->bloodPressure() : null, $visit->pulse ? 'Pulse '.$visit->pulse : null,
                $visit->temperature ? $visit->temperature.' °F' : null, $visit->weight ? $visit->weight.' kg' : null, $visit->sugar ? 'Sugar '.$visit->sugar : null])) ?: '—' }}</dd>
        </div>
    </dl>

    @if ($amendments->isNotEmpty())
        <div class="mt-4 border-t border-line pt-3" data-amendments>
            <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-faint">Amendments</h4>
            @foreach ($amendments as $a)
                <div class="mb-2 rounded-lg bg-surface-sunken/60 p-2 text-xs" wire:key="am-{{ $a->id }}">
                    <p><strong>{{ $a->field }}</strong> · {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} · {{ $a->user?->name }}</p>
                    <p class="text-ink-muted">Was: {{ $a->before ?? 'blank' }}</p>
                    <p>Now: {{ $a->after ?? 'blank' }}</p>
                    <p class="text-ink-faint">Why: {{ $a->reason }}</p>
                </div>
            @endforeach
        </div>
    @endif
</x-ui.card>
