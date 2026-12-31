<?php

/**
 * PostNuke HTML helpers
 *
 * Part of the PostNuke Content Management System. Based on:
 * - PHP-NUKE Web Portal System - http://phpnuke.org/
 * - Thatware - http://thatware.org/
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jim McDonald
 * @copyright Copyright (c) 2001 by the Post-Nuke Development Team <http://www.postnuke.com/>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU General Public License 2 or later
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace,Squiz.Classes.ValidClassName.NotPascalCase -- PostNuke's own global class name, kept for code outside core that uses it

/**
 * Set incoming text to be copied verbatim to the output buffer
 *
 * $const _PNH_VERBATIMINPUT Do not parse incoming text
 */

define('_PNH_VERBATIMINPUT', 0);

/**
 * Set incoming text to be parsed for display before putting in the output buffer
 *
 * $const _PNH_PARSEINPUT Parse incoming text
 */
define('_PNH_PARSEINPUT', 1);

/**
 * HTML creation and display functions
 *
 * Every generator method returns an HTML string. Callers assemble the final
 * page by concatenating the returned strings. Use GetOutput() or PrintPage()
 * to attach the accumulated headers and emit or return the complete page.
 *
 * <B>Example</B>
 * <pre>
 * $myhtml = new pnHTML();
 * $body  = $myhtml->generateStartPage();
 * $body .= $myhtml->generateFormStart('colorchosen.php');
 * $body .= $myhtml->generateFormHidden('color', 'blue');
 * $body .= $myhtml->generateText('Is this the color you want?');
 * $body .= $myhtml->generateFormSubmit('That\'s the color I want');
 * $body .= $myhtml->generateFormEnd();
 * $body .= $myhtml->generateEndPage();
 * $myhtml->PrintPage($body);
 * </pre>
 *
 * @package PostNuke
 * @author Jim McDonald
 * @author Patrick Kellum
 * @link http://www.postnuke.com/ The Official PostNuke website
 * @copyright (C) 2001, 2002 by the Post-Nuke Development Team
 * @version $Revision$
 * @todo need to add text sanitizer
 */
class pnHTML
{
    /*==============================================================================*
     |                               Properties                                     |
     *==============================================================================*/

    /**
     * Specific headers which must be printed prior to the main body of HTML
     *
     * @access private
     * @var array $header
     */
    public $header;

    /**
     * Parse text for output?
     *
     * @access private
     * @var int $parse
     */
    public $parse;

    /**
     * Current tab index value
     *
     * @access private
     * @var int $tabindex
     */
    public $tabindex;

    /**
     * File upload mode
     *
     * @access private
     * @since 1.13 - 2002/01/23
     * @var int $fileupload
     */
    public $fileupload;

    /*==============================================================================*
     |                             Methods: Base                                    |
     *==============================================================================*/


    /**
     * pnHTML constructor.
     */
    public function __construct()
    {
        $this->header =  [];
        $this->parse = _PNH_PARSEINPUT;
        $this->tabindex = 0;
        $this->fileupload = 0;
    }

    /**
     * Retrieve the current input state
     *
     * @access public
     * @since 1.13 - 2002/01/23
     * @return int Current input state
     * @see SetInputMode()
     */
    public function GetInputMode()
    {
        // The ONLY time this should be accessed directly
        return $this->parse;
    }

    /**
     * Set state of the input stream
     *
     * @access public
     * @since 1.14 - 2002/01/29
     * @param int $st Input state to set to
     * @return int Previous state
     * @see GetInputMode()
     */
    public function SetInputMode($st)
    {
        $pre = $this->GetInputMode();
        switch ($st) {
            case _PNH_VERBATIMINPUT:
                // The ONLY time this should be accessed directly
                $this->parse = _PNH_VERBATIMINPUT;
                break;
            default:
            case _PNH_PARSEINPUT:
                // The ONLY time this should be accessed directly
                $this->parse = _PNH_PARSEINPUT;
                break;
        }

        return $pre;
    }


    /*==============================================================================*
     |                            Methods: Output                                   |
     *==============================================================================*/

    /**
     * Return the full HTML output — accumulated headers plus the supplied body.
     *
     * @access public
     * @since 1.15 - 2002/01/30
     * @param string $body The assembled HTML body (from generate*() calls)
     * @return string An HTML string
     */
    public function GetOutput(string $body): string
    {
        return implode("\n", $this->header) . "\n" . $body;
    }

    /**
     * Send the accumulated HTTP headers and print the supplied HTML body.
     *
     * @access public
     * @param string $body The assembled HTML body (from generate*() calls)
     * @return void
     */
    public function PrintPage(string $body): void
    {
        // Headers set by the system
        foreach ($this->header as $headerline) {
            header($headerline);
        }

        print $body;
    }

    /*==============================================================================*
     |                             Methods: Misc                                    |
     *==============================================================================*/

    /**
     * Generate the appropriate HTML tags for a valid start to HTML output.
     *
     * @access public
     * @return string The HTML string
     * @see generateEndPage()
     */
    public function generateStartPage(): string
    {
        ob_start();
        print '<table class="w-100 border-0" cellpadding="0" cellspacing="0"><tr><td class="text-left align-top">';

        $output = ob_get_contents();
        @ob_end_clean();

        return $output;
    }

    /**
     * Generate the appropriate HTML tags for a valid end to HTML output.
     *
     * @access public
     * @return string The HTML string
     * @see generateStartPage()
     */
    public function generateEndPage(): string
    {
        global $index;
        $index = pnVarCleanFromInput('module') ? 0 : 1;

        ob_start();
        print '</td></tr></table>';
        $output = ob_get_contents();
        @ob_end_clean();

        return $output;
    }


    /*==============================================================================*
     |                             Methods: Text                                    |
     *==============================================================================*/

    /**
     * Generate free-form text, parsed according to the current input mode.
     *
     * @access public
     * @param string $text The text string to add
     * @return string The processed text
     */
    public function generateText($text): string
    {
        if ($this->GetInputMode() == _PNH_PARSEINPUT) {
            $text = pnVarPrepForDisplay($text);
        }

        return $text;
    }


    /**
     * Generate a run of HTML line breaks.
     *
     * @access public
     * @param int $numbreaks number of linebreaks to add
     * @return string The HTML string
     */
    public function generateLinebreak($numbreaks = 1): string
    {
        $out = '';
        for ($i = 0; $i < $numbreaks; $i++) {
            $out .= '<br />';
        }

        return $out;
    }


    /*==============================================================================*
     |                             Methods: Forms                                   |
     *==============================================================================*/

    /**
     * Generate HTML tags to start a form.
     *
     * @access public
     * @param string $action the URL that this form should go to on submission
     * @return string The HTML string
     */
    public function generateFormStart($action): string
    {
        return '<form'
            . ' action="' . pnVarPrepForDisplay($action) . '"'
            . ' method="post"'
            . ' enctype="' . ((empty($this->fileupload)) ? 'application/x-www-form-urlencoded' : 'multipart/form-data') . '"'
            . '>'
        ;
    }

    /**
     * Generate HTML tags to end a form.
     *
     * @access public
     * @return string The HTML string
     */
    public function generateFormEnd(): string
    {
        return '</form>';
    }

    /**
     * Generate HTML tags for a submission button as part of a form.
     *
     * @access public
     * @param string $label (optional) the name of the submission button.  This
     * defaults to <code>'Submit'</code>
     * @param string $accesskey (optional) accesskey to active this button
     * @return string The HTML string
     */
    public function generateFormSubmit($label = 'Submit', $accesskey = ''): string
    {
        $this->tabindex++;
        return '<input class="btn btn-primary"'
            . ' type="submit"'
            . ' value="' . pnVarPrepForDisplay($label) . '"'
            . ' align="middle"'
            . ((empty($accesskey)) ? '' : ' accesskey="' . pnVarPrepForDisplay($accesskey) . '"')
            . ' tabindex="' . $this->tabindex . '"'
            . ' />'
        ;
    }


    /**
     * Generate HTML tags for a hidden field as part of a form.
     *
     * @access public
     * @param mixed $fieldname the name of the hidden field.  can also be an array.
     * @param string $value the value of the hidden field
     * @return string The HTML string (empty when $fieldname is empty)
     */
    public function generateFormHidden($fieldname, $value = ''): string
    {
        if (empty($fieldname)) {
            return '';
        }

        if (is_array($fieldname)) {
            $output = '';
            foreach ($fieldname as $n => $v) {
                $output .= '<input'
                    . ' type="hidden"'
                    . ' name="' . pnVarPrepForDisplay($n) . '"'
                    . ' id="' . pnVarPrepForDisplay($n) . '"'
                    . ' value="' . pnVarPrepForDisplay($v) . '"'
                    . '/>'
                ;
            }
        } else {
            $output = '<input'
                . ' type="hidden"'
                . ' name="' . pnVarPrepForDisplay($fieldname) . '"'
                . ' id="' . pnVarPrepForDisplay($fieldname) . '"'
                . ' value="' . pnVarPrepForDisplay($value) . '"'
                . ' />'
            ;
        }

        return $output;
    }
}
