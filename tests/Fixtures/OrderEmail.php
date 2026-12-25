<?php

namespace Typefoundry\Letterpress\Blade\Tests\Fixtures;

use Typefoundry\Letterpress\Email\AsEmail;

#[AsEmail(template: 'emails.order')]
final readonly class OrderEmail
{
    /**
     * @param list<array{string, int}> $items name, cents
     */
    public function __construct(
        public string $customer,
        public array $items,
    ) {
    }

    public function getSubject(): string
    {
        return 'Order of '.$this->customer;
    }

    public function total(): int
    {
        return array_sum(array_column($this->items, 1));
    }
}
