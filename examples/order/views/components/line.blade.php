@props(['name', 'price'])
<Row nostack>
    <Column><Text {{ $attributes }}>{{ $name }}</Text></Column>
    <Column class="text-right"><Text {{ $attributes->merge(['align' => 'right']) }}>{{ number_format($price, 2) }} €</Text></Column>
</Row>
