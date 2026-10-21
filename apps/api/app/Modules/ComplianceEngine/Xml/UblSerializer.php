<?php

namespace App\Modules\ComplianceEngine\Xml;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Serializes a UblNode tree with DOM (never by string concatenation). Output is
 * deterministic: same tree, same bytes. Namespaces are declared once on the root with
 * fixed prefixes, as in UBL 2.1 (XML Implementation Standard v1.2 §12).
 */
final class UblSerializer
{
    public const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';

    public const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    public const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    public const NS_EXT = 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2';

    private const NAMESPACES = [
        'cac' => self::NS_CAC,
        'cbc' => self::NS_CBC,
        'ext' => self::NS_EXT,
    ];

    public function serialize(UblNode $root): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $dom->preserveWhiteSpace = false;

        $element = $dom->createElementNS(self::NS_INVOICE, $root->name);
        foreach (self::NAMESPACES as $prefix => $uri) {
            $element->setAttributeNS('http://www.w3.org/2000/xmlns/', "xmlns:{$prefix}", $uri);
        }
        $dom->appendChild($element);

        foreach ($root->children as $child) {
            $this->append($dom, $element, $child);
        }

        return (string) $dom->saveXML();
    }

    private function append(DOMDocument $dom, DOMElement $parent, UblNode $node): void
    {
        $namespace = self::NAMESPACES[$node->prefix] ?? throw new InvalidArgumentException("Unknown prefix '{$node->prefix}'.");

        // Attach before filling: a detached element would redeclare its namespaces on
        // every descendant instead of inheriting them from the root.
        $element = $parent->appendChild($dom->createElementNS($namespace, "{$node->prefix}:{$node->name}"));

        foreach ($node->attributes as $name => $value) {
            $element->setAttribute($name, $value);
        }
        if ($node->text !== null) {
            $element->appendChild($dom->createTextNode($node->text));
        }
        foreach ($node->children as $child) {
            $this->append($dom, $element, $child);
        }
    }
}
