<?php

namespace App\Modules\ComplianceEngine\Xml;

/**
 * Immutable UBL element tree. Mappers build it; UblSerializer turns it into XML.
 *
 * The factories return null for missing values and for aggregates without children, and
 * null children are dropped, so empty elements never reach the output
 * (XML Implementation Standard v1.2, BR-KSA-F-03).
 */
final readonly class UblNode
{
    /**
     * @param  array<string, string>  $attributes  serialized in the given order
     * @param  list<UblNode>  $children
     */
    public function __construct(
        public string $prefix,
        public string $name,
        public ?string $text = null,
        public array $attributes = [],
        public array $children = [],
    ) {}

    /** @param  array<string, string>  $attributes */
    public static function cbc(string $name, string|int|null $value, array $attributes = []): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return new self('cbc', $name, (string) $value, $attributes);
    }

    /** @param  list<UblNode|null>  $children */
    public static function cac(string $name, array $children): ?self
    {
        $children = array_values(array_filter($children));

        return $children === [] ? null : new self('cac', $name, null, [], $children);
    }

    /**
     * An aggregate the UBL schema requires even when it has no content.
     *
     * @param  list<UblNode|null>  $children
     */
    public static function requiredCac(string $name, array $children): self
    {
        return new self('cac', $name, null, [], array_values(array_filter($children)));
    }

    /** @param  list<UblNode|null>  $children */
    public static function root(string $name, array $children): self
    {
        return new self('', $name, null, [], array_values(array_filter($children)));
    }
}
