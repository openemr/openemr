<?php

namespace OpenEMR\FHIR\R4;

/*!
 * This class was generated with the PHPFHIR library (https://github.com/dcarbone/php-fhir) using
 * class definitions from HL7 FHIR (https://www.hl7.org/fhir/)
 *
 * Class creation date: June 14th, 2019
 *
 * PHPFHIR Copyright:
 *
 * Copyright 2016-2017 Daniel Carbone (daniel.p.carbone@gmail.com)
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *        http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 */

class PHPFHIRResponseParser
{
    /**
     * If response is XML, these arguments will be passed into the \SimpleXMLElement constructor
     * @see http://php.net/manual/en/libxml.constants.php for a list of options.
     * @var int
     */
    public static $sxeArgs;

    /** @var PHPFHIRParserMap */
    private $_parserMap;

    /**
     * Constructor
     *
     * @param bool $registerAutoloader
     */
    public function __construct($registerAutoloader = true)
    {
        self::$sxeArgs ??= LIBXML_COMPACT | LIBXML_NSCLEAN;

        if ($registerAutoloader) {
            self::registerAutoloader();
        }

        $this->_parserMap = new PHPFHIRParserMap();
    }

    /**
     * @param string $input
     * @return object Root object type depends on initial query type and parameters
     */
    public function parse($input)
    {
        if (!is_string($input)) {
            throw $this->createNonStringArgumentException($input);
        }

        return match (substr($input, 0, 1)) {
            '<' => $this->parseXML($input),
            '{' => $this->parseJson($input),
            default => throw new \RuntimeException(sprintf(
                '%s::parse - Unable to determine response type, expected JSON or XML.',
                static::class
            )),
        };
    }

    /**
     * @param string $input
     * @return object
     */
    private function parseJson($input)
    {
        $decoded = json_decode($input, true);

        $lastError = json_last_error();
        if (JSON_ERROR_NONE === $lastError) {
            return $this->parseJsonObject($decoded, $decoded['resourceType']);
        }

        throw new \DomainException(sprintf(
            '%s::parse - Error encountered while decoding json input.  Error code: %s',
            static::class,
            $lastError
        ));
    }

    /**
     * @param string $input
     * @return object
     */
    private function parseXML($input)
    {
        libxml_use_internal_errors(true);
        $sxe = new \SimpleXMLElement($input, self::$sxeArgs);
        libxml_use_internal_errors(false);

        return $this->parseXMLNode($sxe, $sxe->getName());
    }

    /**
     * @param array $jsonEntry
     * @param string $fhirElementName
     * @return mixed
     */
    private function parseJsonObject($jsonEntry, $fhirElementName)
    {
        if ('html' === $fhirElementName) {
            return $jsonEntry;
        }

        if (str_contains($fhirElementName, '-primitive') || str_contains($fhirElementName, '-list')) {
            return $jsonEntry;
        }

        $map = $this->tryGetMapEntry($fhirElementName);

        $fullClassName = $map['fullClassName'];
        $properties = $map['properties'];

        $object = new $fullClassName();

        // This indicates we are at a primitive value...
        if (is_scalar($jsonEntry)) {
            if (isset($properties['value'])) {
                $propertyMap = $properties['value'];
                $setter = $propertyMap['setter'];
                $element = $propertyMap['element'];

                if (sprintf('%s-primitive', $fhirElementName) === $element || sprintf('%s-list', $fhirElementName) === $element) {
                    $object->$setter($jsonEntry);
                } else {
                    $this->triggerPropertyNotFoundError($fhirElementName, 'value');
                }
            } else {
                $this->triggerPropertyNotFoundError($fhirElementName, 'value');
            }
        } elseif (isset($jsonEntry['resourceType']) && $jsonEntry['resourceType'] !== $fhirElementName) { // TODO:
            // This is probably very not ok...
            $propertyMap = $properties[$jsonEntry['resourceType']];
            $setter = $propertyMap['setter'];
            $element = $propertyMap['element'];
            $object->$setter($this->parseJsonObject($jsonEntry, $element));
        } else {
            foreach ($jsonEntry as $k => $v) {
                switch ($k) {
                    case 'resourceType':
                    case 'fhir_comments':
                        continue 2;
                }

                if (!isset($properties[$k])) {
                    $this->triggerPropertyNotFoundError($fhirElementName, $k);
                    continue;
                }

                $propertyMap = $properties[$k];
                $setter = $propertyMap['setter'];
                $element = $propertyMap['element'];

                if (is_array($v)) {
                    $firstKey = key($v);

                    if (is_string($firstKey)) {
                        $object->$setter($this->parseJsonObject($v, $element));
                    } else {
                        foreach ($v as $child) {
                            $object->$setter($this->parseJsonObject($child, $element));
                        }
                    }
                } else {
                    $object->$setter($this->parseJsonObject($v, $element));
                }
            }
        }

        return $object;
    }

    /**
     * @param string $fhirElementName
     * @return mixed
     */
    private function parseXMLNode(\SimpleXMLElement $element, $fhirElementName)
    {
        if ('html' === $fhirElementName) {
            return $element->saveXML();
        }

        if (str_contains($fhirElementName, '-primitive') || str_contains($fhirElementName, '-list')) {
            return (string)$element;
        }

        $map = $this->tryGetMapEntry($fhirElementName);

        $fullClassName = $map['fullClassName'];
        $properties = $map['properties'];

        $object = new $fullClassName();

        /** @var \SimpleXMLElement $attribute */
        foreach ($element->attributes() as $attribute) {
            $childName = $attribute->getName();
            if (!isset($properties[$childName])) {
                $this->triggerPropertyNotFoundError($fhirElementName, $childName);
                continue;
            }

            $propertyMap = $properties[$childName];
            $setter = $propertyMap['setter'];

            $object->$setter((string)$attribute);
        }

        /** @var \SimpleXMLElement $childElement */
        foreach ($element->children() as $childElement) {
            $childName = $childElement->getName();
            if (!isset($properties[$childName])) {
                $this->triggerPropertyNotFoundError($fhirElementName, $childName);
                continue;
            }

            $propertyMap = $properties[$childName];
            $setter = $propertyMap['setter'];
            $element = $propertyMap['element'];

            $object->$setter($this->parseXMLNode($childElement, $element));
        }

        return $object;
    }

    /**
     * @param string $fhirElementName
     * @return array
     */
    private function tryGetMapEntry($fhirElementName)
    {
        if (!isset($this->_parserMap[$fhirElementName])) {
            throw new \RuntimeException(sprintf(
                'Element map does not contain entry for "%s".  This indicates either malformed response or bug in class generation.',
                $fhirElementName
            ));
        }

        return $this->_parserMap[$fhirElementName];
    }

    /**
     * @param string $fhirElementName
     * @param string $propertyName
     * @return bool
     */
    private function triggerPropertyNotFoundError($fhirElementName, $propertyName): bool
    {
        return trigger_error(sprintf(
            'Could not find mapped property called "%s" on object "%s".  This could indicate malformed response or bug in class generator.',
            $propertyName,
            $fhirElementName
        ));
    }

    /**
     * @param mixed $input
     */
    private function createNonStringArgumentException($input): \InvalidArgumentException
    {
        return new \InvalidArgumentException(sprintf(
            '%s::parse - Argument 1 expected to be string, %s seen.',
            static::class,
            gettype($input)
        ));
    }

    private static function registerAutoloader()
    {
        $autoloaderClass = __NAMESPACE__ . '\PHPFHIRAutoloader';
        $autoloaderClassFile = __DIR__ . '/PHPFHIRAutoloader.php';

        if (!class_exists($autoloaderClass, false)) {
            if (!file_exists($autoloaderClassFile)) {
                throw new \RuntimeException(sprintf(
                    'PHPFHIRAutoloader class is not defined and was not found at expected location "%s".',
                    $autoloaderClassFile
                ));
            }

            require $autoloaderClassFile;
        }

        $autoloaderClass::register();
    }
}
