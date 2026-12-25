<?php

namespace Typefoundry\Letterpress\Blade\Tests\Fixtures;

use Typefoundry\Letterpress\Component\AsEmailComponent;

#[AsEmailComponent]
final class Price
{
    public int $cents;

    public function formatted(): string
    {
        return number_format($this->cents / 100, 2).' €';
    }
}
