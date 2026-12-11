<dl class="tpz-native-order-totals" aria-label="Order Summary">
    @foreach(['subtotal' => 'Subtotal', 'discount_total' => 'Discount', 'vat_total' => 'Recorded VAT', 'grand_total' => 'Order Total (AED)'] as $field => $label)
        <div @class(['tpz-native-order-total' => $field === 'grand_total'])><dt>{{ $label }}</dt><dd>{{ isset($totals[$field]) ? 'AED '.number_format((float) $totals[$field], 2) : 'Not recorded' }}</dd></div>
    @endforeach
</dl>
