<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\Contracts\Support\Htmlable;

/**
 * The content of a component in its template: {{ $slot }}, {{ $footer }} of <Slot name="footer">. Rendered where it is
 * printed, in the width, the color and the gap of the box there.
 */
final readonly class EmailSlot implements Htmlable, \Stringable
{
    /**
     * @param (\Closure(): string)|null $render null: the tag gives no content
     *
     * @internal
     */
    public function __construct(
        private ?\Closure $render,
    ) {
    }

    /**
     * Whether the tag gives no content: known without rendering it.
     */
    public function isEmpty(): bool
    {
        return null === $this->render;
    }

    public function isNotEmpty(): bool
    {
        return !$this->isEmpty();
    }

    public function toHtml(): string
    {
        return null !== $this->render ? ($this->render)() : '';
    }

    public function __toString(): string
    {
        return $this->toHtml();
    }
}
