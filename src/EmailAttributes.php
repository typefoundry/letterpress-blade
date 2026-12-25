<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\View\ComponentAttributeBag;
use Typefoundry\Letterpress\Component\ComponentAttributes;

/**
 * $attributes of the template of a component: the bag of Blade, {{ $attributes->merge(['class' => 'card']) }}. Its values
 * are escaped when they are printed.
 */
final class EmailAttributes extends ComponentAttributeBag
{
    /**
     * @param array<string, mixed> $attributeDefaults
     * @param bool                 $escape            not used: a value is escaped once, when it is printed
     */
    public function merge(array $attributeDefaults = [], $escape = true): static
    {
        return parent::merge($attributeDefaults, false);
    }

    public function __toString(): string
    {
        return (string) new ComponentAttributes($this->attributes);
    }
}
