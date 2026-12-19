<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;
use XMLWriter;

/** XXE-hardened XML and SOAP builder/parser with zero third-party dependencies. */
final class XmlHelper
{
    public const int DEFAULT_MAX_BYTES = 8388608;

    public const int DEFAULT_MAX_DEPTH = 64;

    public const int DEFAULT_MAX_NODES = 20000;

    /**
     * Safely parse XML into a DOMDocument with XXE, DTD, XInclude, and network resolution blocked.
     */
    public static function parseDom(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES): DOMDocument
    {
        if ($xml === '' || strlen($xml) > $maxBytes) {
            throw new InvalidArgumentException('xml_size_invalid');
        }
        if (str_contains($xml, "\0")) {
            throw new InvalidArgumentException('xml_null_byte_forbidden');
        }
        // Fail closed before libxml parses any DTD, entity declaration, or XInclude.
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY|ELEMENT|ATTLIST|NOTATION)\b/i', $xml) === 1) {
            throw new InvalidArgumentException('xml_dtd_or_entity_forbidden');
        }
        if (preg_match('/http:\/\/www\.w3\.org\/2001\/XInclude/i', $xml) === 1) {
            throw new InvalidArgumentException('xml_xinclude_forbidden');
        }
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $dom->validateOnParse = false;
            $dom->preserveWhiteSpace = false;
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            $errors = libxml_get_errors();
            libxml_clear_errors();
            if (! $loaded || $errors !== [] || $dom->documentElement === null) {
                throw new InvalidArgumentException('xml_parse_failed');
            }
            if ($dom->doctype !== null) {
                throw new InvalidArgumentException('xml_dtd_or_entity_forbidden');
            }

            return $dom;
        } finally {
            libxml_use_internal_errors($previousErrors);
        }
    }

    /**
     * Safely parse XML into an associative PHP array with XXE & depth protection.
     *
     * @return array<string, mixed>
     */
    public static function parse(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxDepth = self::DEFAULT_MAX_DEPTH): array
    {
        $dom = self::parseDom($xml, $maxBytes);
        $nodes = 0;
        $root = $dom->documentElement;
        if (! $root instanceof DOMElement) {
            throw new InvalidArgumentException('xml_parse_failed');
        }

        return [$root->localName => self::elementToValue($root, 0, $maxDepth, $nodes)];
    }

    /**
     * Build well-formed XML using XMLWriter (auto-escaped).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $attributes
     */
    public static function build(string $rootElement, array $data, ?string $namespace = null, array $attributes = [], bool $declaration = true): string
    {
        self::assertElementName($rootElement);
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->setIndent(false);
        if ($declaration) {
            $writer->startDocument('1.0', 'UTF-8');
        }
        if ($namespace !== null && $namespace !== '') {
            $writer->startElementNS(null, $rootElement, $namespace);
        } else {
            $writer->startElement($rootElement);
        }
        foreach ($attributes as $attrName => $attrValue) {
            self::assertElementName((string) $attrName);
            $writer->writeAttribute((string) $attrName, (string) $attrValue);
        }
        self::writeChildren($writer, $data, 0);
        $writer->endElement();
        if ($declaration) {
            $writer->endDocument();
        }

        return $writer->outputMemory();
    }

    /**
     * Build a SOAP 1.1 or SOAP 1.2 envelope.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $headers
     */
    public static function soapEnvelope(string $actionElement, array $body, string $namespace, array $headers = [], string $soapVersion = '1.1'): string
    {
        self::assertElementName($actionElement);
        $soapNs = match ($soapVersion) {
            '1.1' => 'http://schemas.xmlsoap.org/soap/envelope/',
            '1.2' => 'http://www.w3.org/2003/05/soap-envelope',
            default => throw new InvalidArgumentException('unsupported_soap_version'),
        };
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNS('soap', 'Envelope', $soapNs);
        if ($headers !== []) {
            $writer->startElementNS('soap', 'Header', null);
            self::writeChildren($writer, $headers, 0);
            $writer->endElement();
        }
        $writer->startElementNS('soap', 'Body', null);
        $writer->startElementNS(null, $actionElement, $namespace);
        self::writeChildren($writer, $body, 0);
        $writer->endElement();
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * Safely parse a SOAP 1.1 / 1.2 response and return the contents of <Body>.
     *
     * @return array<string, mixed>
     */
    public static function parseSoapBody(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES): array
    {
        $dom = self::parseDom($xml, $maxBytes);
        $root = $dom->documentElement;
        if (! $root instanceof DOMElement) {
            throw new InvalidArgumentException('soap_envelope_invalid');
        }
        $nodes = 0;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->localName) === 'body') {
                $body = [];
                foreach ($child->childNodes as $item) {
                    if ($item instanceof DOMElement) {
                        $body[$item->localName] = self::elementToValue($item, 0, self::DEFAULT_MAX_DEPTH, $nodes);
                    }
                }

                return $body;
            }
        }

        throw new InvalidArgumentException('soap_body_missing');
    }

    private static function elementToValue(DOMElement $element, int $depth, int $maxDepth, int &$nodes): mixed
    {
        if ($depth > $maxDepth || ++$nodes > self::DEFAULT_MAX_NODES) {
            throw new InvalidArgumentException('xml_complexity_limit');
        }
        $attributes = [];
        if ($element->hasAttributes()) {
            foreach ($element->attributes as $attr) {
                $attributes[$attr->nodeName] = $attr->nodeValue;
            }
        }
        $children = [];
        $hasElementChildren = false;
        $text = '';
        foreach ($element->childNodes as $child) {
            if ($child->nodeType === XML_ENTITY_REF_NODE || $child->nodeType === XML_ENTITY_DECL_NODE || $child->nodeType === XML_DOCUMENT_TYPE_NODE) {
                throw new InvalidArgumentException('xml_dtd_or_entity_forbidden');
            }
            if ($child instanceof DOMElement) {
                $hasElementChildren = true;
                $name = $child->localName;
                $value = self::elementToValue($child, $depth + 1, $maxDepth, $nodes);
                if (array_key_exists($name, $children)) {
                    if (! is_array($children[$name]) || ! array_is_list($children[$name])) {
                        $children[$name] = [$children[$name]];
                    }
                    $children[$name][] = $value;
                } else {
                    $children[$name] = $value;
                }
            } elseif ($child instanceof DOMNode && in_array($child->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], true)) {
                $text .= $child->nodeValue;
            }
        }
        if (! $hasElementChildren) {
            if ($attributes !== []) {
                return ['@attributes' => $attributes, '@value' => $text];
            }

            return $text;
        }
        if ($attributes !== []) {
            $children['@attributes'] = $attributes;
        }

        return $children;
    }

    /** @param array<string, mixed> $data */
    private static function writeChildren(XMLWriter $writer, array $data, int $depth): void
    {
        if ($depth > self::DEFAULT_MAX_DEPTH) {
            throw new InvalidArgumentException('xml_depth_limit');
        }
        foreach ($data as $key => $value) {
            if ($key === '@attributes' || $key === '@value') {
                continue;
            }
            $name = (string) $key;
            self::assertElementName($name);
            if ($value === null) {
                continue;
            }
            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $item) {
                    self::writeElement($writer, $name, $item, $depth + 1);
                }

                continue;
            }
            self::writeElement($writer, $name, $value, $depth + 1);
        }
    }

    private static function writeElement(XMLWriter $writer, string $name, mixed $value, int $depth): void
    {
        $writer->startElement($name);
        if (is_array($value)) {
            if (isset($value['@attributes']) && is_array($value['@attributes'])) {
                foreach ($value['@attributes'] as $attrName => $attrValue) {
                    self::assertElementName((string) $attrName);
                    $writer->writeAttribute((string) $attrName, (string) $attrValue);
                }
            }
            if (array_key_exists('@value', $value)) {
                $writer->text(self::scalarToString($value['@value']));
            } else {
                self::writeChildren($writer, $value, $depth);
            }
        } else {
            $writer->text(self::scalarToString($value));
        }
        $writer->endElement();
    }

    private static function scalarToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        throw new InvalidArgumentException('xml_value_not_scalar');
    }

    private static function assertElementName(string $name): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9._:-]{0,127}\z/D', $name) !== 1) {
            throw new InvalidArgumentException('xml_invalid_name:'.$name);
        }
    }
}
