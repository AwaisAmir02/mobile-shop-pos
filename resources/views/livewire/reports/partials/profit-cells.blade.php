{{-- The figures of one Projects::profitOf() row, for a project or a retainer. --}}
<td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($row['billed'] + $row['exchange'], 2) }}</td>
<td class="px-4 py-2.5 text-sm text-ink-muted">{{ \App\Actions\Timesheets::format($row['hours']) }}</td>
<td class="px-4 py-2.5 text-sm text-ink-muted">Rs {{ number_format($row['labour'], 2) }}</td>
<td class="px-4 py-2.5 text-sm text-ink-muted">Rs {{ number_format($row['expenses'], 2) }}</td>
<td class="px-4 py-2.5 text-sm font-semibold {{ $row['profit'] < 0 ? 'text-danger' : 'text-ink' }}">Rs {{ number_format($row['profit'], 2) }}</td>
<td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['margin'] !== null ? $row['margin'].'%' : '—' }}</td>
