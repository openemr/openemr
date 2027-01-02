<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Vinish K <vinish@zhservices.com>
 * @copyright Copyright (c) 2011 ZMG LLC <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Rx;

/*
 * Proper usage for XmlToArrayParserHtmlFix class:
 * $xmltoarray = new XmlToArrayParserHtmlFix(); //create instance of class
 * $xmltoarray->xmlparser_setoption(XML_OPTION_SKIP_WHITE, 1); //set options same as xml_parser_set_option
 * $xmltoarray->xmlparser_setoption(XML_OPTION_CASE_FOLDING, 0);
 * $xmltoarray->xmlparser_fix_into_struct($xmlstring); //fixes html values for XML
 * $array = $xmltoarray->createArray(); //creates an array with fixed html values
 * foreach($array as $key => $value){
 *	$array[$key] = $xmltoarray->fix_html_entities($value); //returns proper html values
 * }
 */
class XmlToArrayParserHtmlFix
{
    public $values;
    public $index;
    public $thearray;
    public $parser;

    public function __construct()
    {
        $this->values = [];
        $this->index  = [];
        $this->thearray  = [];
        $this->parser = xml_parser_create();
    }

    /**
     * xmlparser_setoption sets XML options based on xml_parser_set_option options.
     *
     * @param int $optionName - The name of the option from the xml_parser_set_option list.
     * @param bool|int|string $value - The value to set for the option.
     */
    public function xmlparser_setoption(int $optionName, bool|int|string $value): void
    {
        xml_parser_set_option($this->parser, $optionName, $value);
    }

    /**
     * xmlparser_fix_into_struct fixes the XML and passes the XML into the struct parser.
     *
     * @param $xml - A string XML value.
     */
    public function xmlparser_fix_into_struct($xml)
    {
        $trans_table = get_html_translation_table(HTML_ENTITIES, ENT_QUOTES);
        $keys = [];
        foreach ($trans_table as $key => $value) {
            if (!in_array($key, ["<", ">", "&", '"', "'", " "], true)) {
                $keys[$key] = $value;
            }
        }

        foreach ($keys as $key => $value) {
            $xml =  preg_replace("/" . $key . "/", $value, (string) $xml);
        }

        $xml =  str_replace("&", "%and%", $xml);

        xml_parse_into_struct($this->parser, $xml, $this->values, $this->index);
        xml_parser_free($this->parser);
    }

    /**
     * createArray creates and returns the array.
     *
     * @return array The associative XML array.
     */
    public function createArray()
    {
        $i = 0;
        $name = $this->values[$i]['tag'] ?? '';
        $this->thearray[$name] = $this->values[$i]['attributes'] ?? '';
        $this->thearray[$name] = $this->structToArray($this->values, $i);
        return $this->thearray;
    }

    /**
     * structToArray() is a recursive function that takes the values and creates the array.
     *
     * @param array $values The values of the XML
     * @param int $i The index value
     * @return array The child
     */
    private function structToArray($values, &$i): array
    {
        $child = [];
        if (isset($values[$i]['value'])) {
            $child[] = $values[$i]['value'];
        }

        while ($i++ < count($values)) {
            if (isset($values[$i])) {
                switch ($values[$i]['type']) {
                    case 'cdata':
                        $child[] = $values[$i]['value'];
                        break;

                    case 'complete':
                        $name = $values[$i]['tag'];
                        if (!empty($name)) {
                            $child[$name] = $values[$i]['value'] ?? '';
                            if (isset($values[$i]['attributes'])) {
                                $child[$name] = $values[$i]['attributes'];
                            }
                        }
                        break;

                    case 'open':
                        $name = $values[$i]['tag'];
                        $size = isset($child[$name]) ? count($child[$name]) : 0;
                        $child[$name][$size] = $this->structToArray($values, $i);
                        break;

                    case 'close':
                        return $child;
                    break;
                }
            }
        }

        return $child;
    }

    /**
     * fix_html_entities replaces all instances of '%and%' with '&', since the xml_parser can't handle '&'.
     *
     * @param string $string A string value.
     * @return string A fixed string with & instead of %and%.
     */
    public function fix_html_entities($string): string
    {
        return str_replace("%and%", "&", $string);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(XmlToArrayParserHtmlFix::class, 'xmltoarray_parser_htmlfix');
