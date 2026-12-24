<?php

/**
 * Reads a CDA XML document into nested arrays.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2022-2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use RuntimeException;
use XMLReader;

/**
 * The array shape is the one the CDA import code has always been given:
 *
 * - The root element's own name and attributes are dropped; its children are the top-level keys.
 * - Attributes and child elements of an element share one array. An attribute wins over a child of
 *   the same name.
 * - An element that repeats under one parent becomes a list. One that appears once does not.
 * - An element with only text is that string, or ['_' => text] when it also has attributes.
 * - Text next to child elements is dropped.
 *
 * XInclude is never resolved. A document that uses it is rejected, so an import can't go ahead with
 * the included data missing.
 */
class XmlExtended
{
    private const XINCLUDE_NAMESPACE = 'http://www.w3.org/2001/XInclude';

    private const TEXT_NODES = [
        XMLReader::TEXT,
        XMLReader::CDATA,
        XMLReader::WHITESPACE,
        XMLReader::SIGNIFICANT_WHITESPACE,
    ];

    private readonly int $parseFlags;

    /**
     * @param bool $allowHugeDocuments lift libxml's size and depth limits. The C-CDA import needs this
     *     because a text node over 10 MB (an embedded document) fails without it. Leave it off where
     *     documents that large aren't expected, so the limits still bound what gets parsed.
     */
    public function __construct(bool $allowHugeDocuments = true)
    {
        $this->parseFlags = $allowHugeDocuments ? LIBXML_COMPACT | LIBXML_PARSEHUGE : LIBXML_COMPACT;
    }

    /**
     * Read an XML file.
     *
     * @return array<string, mixed>
     * @throws RuntimeException if the file can't be read, isn't a well-formed document with child elements,
     *     or uses XInclude
     */
    public function fromFile(string $filename): array
    {
        if (!is_file($filename) || !is_readable($filename)) {
            throw new RuntimeException(sprintf("File '%s' doesn't exist or not readable", $filename));
        }

        return $this->parse(
            fn(XMLReader $reader) => $reader->open($filename, null, $this->parseFlags),
            sprintf('Error reading XML file "%s"', $filename)
        );
    }

    /**
     * Read an XML string. An empty string gives an empty array.
     *
     * @return array<string, mixed>
     * @throws RuntimeException if the string isn't a well-formed document with child elements, or uses XInclude
     */
    public function fromString(string $string): array
    {
        if ($string === '') {
            return [];
        }

        return $this->parse(
            fn(XMLReader $reader) => $reader->XML($string, null, $this->parseFlags),
            'Error reading XML string'
        );
    }

    /**
     * Load a document and read it, turning XMLReader's warnings into exceptions.
     *
     * @param callable(XMLReader): mixed $load
     * @return array<string, mixed>
     */
    private function parse(callable $load, string $errorPrefix): array
    {
        $reader = new XMLReader();
        // libxml reports parse errors as warnings only while internal errors are off. Another caller
        // may have turned them on, so turn them off for this parse and put the setting back after.
        $usedInternalErrors = libxml_use_internal_errors(false);
        set_error_handler(
            static function (int $severity, string $message) use ($errorPrefix): never {
                throw new RuntimeException(sprintf('%s: %s', $errorPrefix, $message), $severity);
            },
            E_WARNING
        );
        try {
            $load($reader);
            // Step onto the root element, past any comments or processing instructions before it.
            do {
                $found = $reader->read();
            } while ($found && $reader->nodeType !== XMLReader::ELEMENT);
            if (!$found) {
                throw new RuntimeException(sprintf('%s: the document has no root element', $errorPrefix));
            }
            if ($reader->namespaceURI === self::XINCLUDE_NAMESPACE) {
                throw new RuntimeException(sprintf('%s: XInclude is not supported', $errorPrefix));
            }
            $document = $reader->isEmptyElement ? '' : $this->readContent($reader, $errorPrefix);
        } finally {
            restore_error_handler();
            libxml_use_internal_errors($usedInternalErrors);
            $reader->close();
        }

        if (is_string($document)) {
            throw new RuntimeException(sprintf('%s: the root element has no child elements', $errorPrefix));
        }

        return $document;
    }

    /**
     * Read what is inside the current element, up to its end tag.
     *
     * @return array<string, mixed>|string the child elements, or the text if there are none
     * @throws RuntimeException on an XInclude element, or if the document ends before the end tag
     */
    private function readContent(XMLReader $reader, string $errorPrefix): array|string
    {
        $elements = [];
        $text = '';

        while (true) {
            // A document that stops before this end tag is truncated, not finished.
            if (!$reader->read()) {
                throw new RuntimeException(sprintf('%s: the document ended before an end tag', $errorPrefix));
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT) {
                break;
            }
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->namespaceURI === self::XINCLUDE_NAMESPACE) {
                    throw new RuntimeException(sprintf('%s: XInclude is not supported', $errorPrefix));
                }
                $name = $reader->name;
                $elements[$name][] = $this->readElement($reader, $errorPrefix);
            } elseif (in_array($reader->nodeType, self::TEXT_NODES, true)) {
                $text .= $reader->value;
            }
        }
        if ($elements === []) {
            return $text;
        }

        return array_map(static fn(array $found): mixed => count($found) === 1 ? $found[0] : $found, $elements);
    }

    /**
     * Read the current element: its attributes, merged with its content.
     *
     * @return array<string, mixed>|string
     */
    private function readElement(XMLReader $reader, string $errorPrefix): array|string
    {
        // Moving to the attributes changes what isEmptyElement reports, so read it first.
        $isEmpty = $reader->isEmptyElement;
        $attributes = [];
        while ($reader->moveToNextAttribute()) {
            $attributes[$reader->localName] = $reader->value;
        }
        $reader->moveToElement();

        $content = $isEmpty ? [] : $this->readContent($reader, $errorPrefix);
        if ($attributes === []) {
            return $content;
        }

        return array_merge(is_string($content) ? ['_' => $content] : $content, $attributes);
    }
}
