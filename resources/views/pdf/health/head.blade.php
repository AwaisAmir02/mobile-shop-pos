{{-- The clinic's letterhead on its clinical printouts: the clinic, then the doctor with their registration number. --}}
<table class="letterhead">
    <tr>
        <td>
            @include('pdf.partials.branded-shop-name', ['shop' => $shop])
            @if ($shop->phone)
                <div class="muted">{{ $shop->phone }}</div>
            @endif
        </td>
        @if (! empty($doctor))
            <td class="doctor">
                <div class="doctor-name">{{ $doctor->displayName() }}</div>
                @if ($doctor->qualifications)
                    <div>{{ $doctor->qualifications }}</div>
                @endif
                @if ($doctor->specialty)
                    <div class="muted">{{ $doctor->specialty }}</div>
                @endif
                @if ($doctor->registration_no)
                    <div class="muted">Reg. no. {{ $doctor->registration_no }}</div>
                @endif
            </td>
        @endif
    </tr>
</table>
<table class="patient">
    <tr>
        <td><span class="k">Patient</span> <strong>{{ $patient->name }}</strong></td>
        <td><span class="k">MR no.</span> {{ $patient->mr_no }}</td>
        <td><span class="k">Age / sex</span> {{ $patient->ageSexLabel() ?: '—' }}</td>
        <td class="r"><span class="k">Date</span> {{ $date->format('d M Y') }}</td>
    </tr>
</table>
