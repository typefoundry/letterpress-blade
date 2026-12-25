@props(['label', 'tone' => 'neutral', 'upperCase' => false])
<span {{ $attributes->merge(['class' => 'badge badge-'.$tone]) }}>{{ $upperCase ? strtoupper($label) : $label }}</span>
