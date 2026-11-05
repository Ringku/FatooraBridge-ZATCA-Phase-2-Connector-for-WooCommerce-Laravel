<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Data;

/**
 * One page of a cursor-paginated list.
 *
 * @template T
 */
final readonly class Page
{
    /** @param  list<T>  $items */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $prevCursor,
    ) {}

    public function hasMore(): bool
    {
        return $this->nextCursor !== null;
    }
}
