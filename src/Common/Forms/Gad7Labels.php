<?php

/**
 * Translated labels for the GAD-7 form.
 *
 * Centralizes the strings consumed by interface/forms/gad7/{new,view,report}.php
 * so static analysis can resolve every reference. Replaces the
 * include-then-use-locals pattern of the legacy gad7.inc.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Samuele Pittore
 * @copyright Copyright (c) 2026 Samuele Pittore
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

final readonly class Gad7Labels
{
    // menu strings
    public string $default;
    public string $not;
    public string $several;
    public string $more;
    public string $nearly;
    public string $somewhat;
    public string $very;
    public string $extremely;

    public string $nosaveExit;
    public string $nosaveConfirm;
    public string $generatePdf;

    public string $formName;
    public string $formTitle;

    // question 8 strings
    public string $q8;
    public string $q8Optional;

    // strings describing the issues
    public string $nervous;
    public string $controlWorry;
    public string $worry;
    public string $relax;
    public string $restless;
    public string $annoyed;
    public string $afraid;
    public string $total;

    /**
     * Meaning of score values, keyed by score.
     *
     * @var array<int, string>
     */
    public array $values;

    public function __construct()
    {
        $this->default = xl('Please select an answer');
        $this->not = xl('Not at all');
        $this->several = xl('Several days');
        $this->more = xl('More than half the days');
        $this->nearly = xl('Nearly every day');
        $this->somewhat = xl('Somewhat difficult');
        $this->very = xl('Very difficult');
        $this->extremely = xl('Extremely difficult');

        $this->nosaveExit = xl("Close without saving");
        $this->nosaveConfirm = xl("Are you sure you'd like to quit without saving your answers?");
        $this->generatePdf = xl("Generate PDF");

        $this->formName = xl("General Anxiety Disorder 7 (GAD-7)");
        $this->formTitle = xl("GAD-7");

        $this->q8 = xl('How difficult have these problems made it to do work, take care of things at home, or get along with other people?');
        $this->q8Optional = '(' . xl('This question is optional and not included in the final score') . ')  ';

        $this->nervous = xl('Feeling nervous, anxious, or on edge');
        $this->controlWorry = xl('Not being able to stop or control worrying');
        $this->worry = xl('Worrying too much about different things');
        $this->relax = xl('Trouble relaxing');
        $this->restless = xl("Being so restless that it's hard to sit still");
        $this->annoyed = xl('Becoming easily annoyed or irritable');
        $this->afraid = xl('Feeling afraid as if something awful might happen');
        $this->total = xl('Total GAD-7 score');

        $this->values = [
            0 => xl('Not at all') . ' (0)',
            1 => xl('Several days') . ' (1)',
            2 => xl('More than half of days') . ' (2)',
            3 => xl('Nearly every day') . ' (3)',
        ];
    }
}
