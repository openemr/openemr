<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ensoftek
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Cqm;

 // This program is the base class to implement XML writer.

class XmlWriterOemr
{
    public $xml;
    public $stack = [];
    public function __construct(public $indent = '  ')
    {
        $this->xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n";
    }
    private function indent()
    {
        for ($i = 0, $j = count($this->stack); $i < $j; $i++) {
            $this->xml .= $this->indent;
        }
    }
    public function push($element, $attributes = [])
    {
        $this->indent();
        $this->xml .= '<' . $element;
        foreach ($attributes as $key => $value) {
            $this->xml .= ' ' . htmlspecialchars((string) $key) . '="' . htmlspecialchars((string) $value) . '"';
        }

        $this->xml .= ">\n";
        $this->stack[] = htmlspecialchars((string) $element);
    }
    public function element($element, $content, $attributes = [])
    {
        $this->indent();
        $this->xml .= '<' . $element;
        foreach ($attributes as $key => $value) {
            $this->xml .= ' ' . htmlspecialchars((string) $key) . '="' . htmlspecialchars((string) $value) . '"';
        }

        $this->xml .= '>' . htmlspecialchars((string) $content) . '</' . htmlspecialchars((string) $element) . '>' . "\n";
    }
    public function emptyelement($element, $attributes = [])
    {
        $this->indent();
        $this->xml .= '<' . htmlspecialchars((string) $element);
        foreach ($attributes as $key => $value) {
            $this->xml .= ' ' . htmlspecialchars((string) $key) . '="' . htmlspecialchars((string) $value) . '"';
        }

        $this->xml .= " />\n";
    }
    public function pop()
    {
        $element = array_pop($this->stack);
        $this->indent();
        $this->xml .= "</" . htmlspecialchars((string) $element) . ">" . "\n";
    }
    public function getXml()
    {
        return $this->xml;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(XmlWriterOemr::class, 'XmlWriterOemr');
