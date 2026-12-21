<table><tr>
    <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])</td>
    <td style="text-align: right;"><div class="title">Booked</div>{{ $parcel->created_at->timezone('Asia/Karachi')->format('d M Y') }}</td>
</tr></table>
<div class="barcode"><img src="{{ $barcode }}" alt=""><div class="number">{{ $parcel->tracking_number }}</div></div>
<div class="to">
    <div class="title">Deliver to</div>
    <div class="city">{{ $parcel->city_name }}</div>
    <div class="name">{{ $parcel->receiver_name }}</div>
    <div>{{ $parcel->receiver_phone }}</div>
    <div>{{ \Illuminate\Support\Str::limit($parcel->receiver_address, 160) }}</div>
</div>
<div class="cod">{{ (float) $parcel->cod_amount > 0 ? 'COLLECT CASH: Rs '.number_format((float) $parcel->cod_amount) : 'NO CASH TO COLLECT' }}</div>
<table class="foot"><tr>
    <td>{{ $parcel->weightLabel() }} · {{ $parcel->pieces }} {{ $parcel->pieces === 1 ? 'piece' : 'pieces' }}@if ($parcel->contents)<br>{{ \Illuminate\Support\Str::limit($parcel->contents, 60) }}@endif</td>
    <td style="text-align: right;">From: {{ \Illuminate\Support\Str::limit($parcel->sender_name, 40) }}@if ($parcel->sender_phone)<br>{{ $parcel->sender_phone }}@endif
        @if ($parcel->reference)<br>Order {{ $parcel->reference }}@endif</td>
</tr></table>
@if ($parcel->special_instructions)<div class="foot" style="margin-top: 4px;"><b>Note:</b> {{ $parcel->special_instructions }}</div>@endif
