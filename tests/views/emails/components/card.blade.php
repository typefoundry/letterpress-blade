@props(['title' => ''])
<Section class="card">
    @if ($title)
        <Heading h3>{{ $title }}</Heading>
    @endif
    {{ $slot }}
    @isset($footer)
        <Text>{{ $footer }}</Text>
    @endisset
</Section>
