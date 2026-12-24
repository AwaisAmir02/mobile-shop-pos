{{-- A sales tax invoice's lines (pdf.invoice): each line's HS code, value excluding tax and its share of the tax. --}}
<table class="items" data-tax-lines>
    <thead>
        <tr>
            <th>Tax breakdown</th>
            <th>HS code</th>
            <th class="text-right">Value excl. tax</th>
            <th class="text-right">Sales tax</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($taxLines as $line)
            <tr>
                <td>{{ $line['item']->product_name }}</td>
                <td>{{ $line['item']->product?->hs_code ?? '-' }}</td>
                <td class="text-right">Rs {{ number_format($line['taxable_value'], 2) }}</td>
                <td class="text-right">Rs {{ number_format($line['tax_amount'], 2) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
