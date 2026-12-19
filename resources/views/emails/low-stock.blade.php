@extends('emails.layout')

@section('eyebrow', 'Stock alert')
@section('heading', count($items) === 1 ? 'A product is running low' : count($items).' products are running low')
@section('preheader', collect($items)->pluck('name')->take(3)->implode(', ').(count($items) > 3 ? ' and more' : '').' at '.$shop->name.'.')

@section('body')
    <p style="margin:0 0 16px;">These products at <strong style="color:#0f172a;">{{ $shop->name }}</strong> just dropped to {{ \App\Models\Product::LOW_STOCK_THRESHOLD }} or fewer:</p>
    <x-email.details>
        @foreach ($items as $item)
            <tr>
                <td style="padding:7px 12px 7px 18px;color:#0f172a;{{ $loop->first ? '' : 'border-top:1px solid #e6ebf2;' }}">{{ $item['name'] }}</td>
                <td align="right" style="padding:7px 18px 7px 12px;white-space:nowrap;color:#b45309;font-weight:700;{{ $loop->first ? '' : 'border-top:1px solid #e6ebf2;' }}">{{ $item['stock'] }} left</td>
            </tr>
        @endforeach
    </x-email.details>
@endsection

@section('action', 'View products')
@section('action_url', route('products.index'))
