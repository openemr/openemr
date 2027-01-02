<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwin@tarevo.com>
 * @copyright Copyright (c) 2027 Juggernaut Systems Express
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PostCalendar;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

#[Group('isolated')]
#[Group('postcalendar')]
final class AdminSubmitCategoryTemplateTest extends TestCase
{
    private function buildTwig(): Environment
    {
        $templatesRoot = dirname(__DIR__, 4) . '/templates';
        $loader = new FilesystemLoader($templatesRoot);
        $twig = new Environment($loader, [
            'strict_variables' => true,
            'autoescape' => 'html',
        ]);

        $identity = static fn (mixed $value): string => (string) ($value ?? '');
        foreach (['text', 'attr', 'attr_url', 'safe_href', 'xlt', 'xla'] as $filter) {
            $twig->addFilter(new TwigFilter($filter, $identity));
        }
        // xlt is used as a filter in this template: {{ 'Add category'|xlt }}
        $twig->addFunction(new TwigFunction(
            'setupHeader',
            static fn (): string => '<!--setupHeader-->',
            ['is_safe' => ['html']]
        ));

        return $twig;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseContext(): array
    {
        $options = static fn (array $pairs): array => array_map(
            static fn (array $p): array => [
                'value' => $p[0],
                'name' => $p[1],
                'selected' => $p[2] ?? '',
            ],
            $pairs
        );

        return [
            'pcDir' => 'PostCalendar',
            'assetVersion' => 82,
            'action' => '/interface/main/calendar/index.php?module=PostCalendar&type=admin&func=categoriesConfirm',
            'FormSubmit' => '<input type="hidden" name="form_action" value="commit"/><button type="submit" name="submit">Save</button>',
            'FormHidden' => '',
            'globals' => [
                'translate_appt_categories' => false,
            ],
            'session' => [
                'language_choice' => 1,
            ],
            '_EDIT_PC_CONFIG_CATDETAILS' => 'Calendar Category Details',
            '_PC_NEW_CAT_TITLE_S' => 'New Category',
            '_PC_REP_CAT_TITLE_S' => 'Category',
            '_PC_CAT_NAME' => 'Name',
            '_PC_CAT_CONSTANT_ID' => 'Constant ID',
            '_PC_CAT_TYPE' => 'Type',
            '_PC_CAT_NAME_XL' => 'Translated Name',
            '_PC_CAT_DESC' => 'Description',
            '_PC_CAT_DESC_XL' => 'Translated Description',
            '_PC_CAT_COLOR' => 'Color',
            '_PC_CAT_DELETE' => 'Delete',
            '_PC_CAT_DUR' => 'Duration',
            '_PC_COLOR_PICK_TITLE' => 'Pick',
            '_PC_ACTIVE' => 'Active',
            '_PC_SEQ' => 'Sequence',
            '_ACO' => 'ACO',
            'RepeatingHeader' => 'Repeating',
            'NoRepeatTitle' => 'No repeat',
            'RepeatTitle' => 'Repeat',
            'RepeatOnTitle' => 'Repeat on',
            'OfTheMonthTitle' => 'of the month',
            'EndDateTitle' => 'End after',
            'NoEndDateTitle' => 'No end date',
            'MonthsTitle' => 'months',
            'DurationHourTitle' => 'hours',
            'DurationMinTitle' => 'minutes',
            'ActiveTitleYes' => 'Yes',
            'ActiveTitleNo' => 'No',
            'AddCategoryTitle' => 'Add category',
            'CloseTitle' => 'Close',
            'ALL_DAY_CAT_TITLE' => 'All day',
            'ALL_DAY_CAT_YES' => 'Yes',
            'ALL_DAY_CAT_NO' => 'No',
            'InputNoRepeat' => 'event_repeat',
            'ValueNoRepeat' => '0',
            'InputRepeat' => 'event_repeat',
            'ValueRepeat' => '1',
            'InputRepeatOn' => 'event_repeat',
            'ValueRepeatOn' => '2',
            'InputRepeatFreq' => 'event_repeat_freq',
            'InputRepeatFreqType' => 'event_repeat_freq_type',
            'InputRepeatOnNum' => 'event_repeat_on_num',
            'InputRepeatOnDay' => 'event_repeat_on_day',
            'InputRepeatOnFreq' => 'event_repeat_on_freq',
            'InputAllDay' => 'end_all_day',
            'ValueAllDay' => '1',
            'ValueAllDayNo' => '0',
            'InputEndDateFreq' => 'end_date_freq',
            'InputEndOn' => 'end_date_flag',
            'InputEndDateFreqType' => 'end_date_type',
            'ValueNoEnd' => '0',
            'ValueEnd' => '1',
            'InputCatType' => 'value_cat_type',
            'InputDurationHour' => 'durationh',
            'InputDurationMin' => 'durationm',
            'InputACO' => 'aco',
            'cat_type' => $options([[0, 'Patient'], [1, 'Provider']]),
            'repeat_freq_type' => $options([[0, 'day', 'selected'], [1, 'week']]),
            'repeat_on_num' => $options([[1, '1st'], [2, '2nd']]),
            'repeat_on_day' => $options([[0, 'Sun'], [1, 'Mon']]),
            'ACO_List' => [
                'patients' => [
                    ['value' => 'patients|appt', 'name' => 'Appts'],
                ],
            ],
            'all_categories' => [
                [
                    'id' => 1,
                    'name' => 'Office Visit',
                    'constantid' => 'office_visit',
                    'desc' => 'Standard visit',
                    'color' => '#ff0000',
                    'value_cat_type' => 0,
                    'event_durationh' => 0,
                    'event_durationm' => 15,
                    'active' => 1,
                    'end_all_day' => 0,
                    'sequence' => 1,
                    'aco' => 'patients|appt',
                    'event_repeat' => 0,
                    'event_repeat_freq' => 1,
                    'event_repeat_freq_type' => 0,
                    'event_repeat_on_num' => 1,
                    'event_repeat_on_day' => 0,
                    'event_repeat_on_freq' => 1,
                    'end_date_flag' => 0,
                    'end_date_type' => 0,
                    'end_date_freq' => 0,
                ],
                [
                    'id' => 5,
                    'name' => 'Custom Cat',
                    'constantid' => 'custom_cat',
                    'desc' => 'Deletable category',
                    'color' => '#00ff00',
                    'value_cat_type' => 0,
                    'event_durationh' => 1,
                    'event_durationm' => 0,
                    'active' => 0,
                    'end_all_day' => 1,
                    'sequence' => 5,
                    'aco' => 'patients|appt',
                    'event_repeat' => 1,
                    'event_repeat_freq' => 2,
                    'event_repeat_freq_type' => 1,
                    'event_repeat_on_num' => 1,
                    'event_repeat_on_day' => 1,
                    'event_repeat_on_freq' => 1,
                    'end_date_flag' => 1,
                    'end_date_type' => 1,
                    'end_date_freq' => 3,
                ],
            ],
        ];
    }

    public function testRendersCategoryNavAndDetailPanes(): void
    {
        $html = $this->buildTwig()->render(
            'calendar/default/admin/submit_category.html.twig',
            $this->baseContext()
        );

        self::assertStringContainsString('data-pc-category-nav="1"', $html);
        self::assertStringContainsString('data-pc-category-details="1"', $html);
        self::assertStringContainsString('Office Visit', $html);
        self::assertStringContainsString('Custom Cat', $html);
        self::assertStringContainsString('id="cat_1_panel"', $html);
        self::assertStringContainsString('id="cat_5_panel"', $html);
        self::assertStringContainsString('data-toggle="pill"', $html);
    }

    public function testActiveAndAllDaySwitchesPostZeroAndOne(): void
    {
        $html = $this->buildTwig()->render(
            'calendar/default/admin/submit_category.html.twig',
            $this->baseContext()
        );

        self::assertMatchesRegularExpression(
            '/name="active\[1\]"\s+value="0"/',
            $html
        );
        self::assertMatchesRegularExpression(
            '/name="active\[1\]"\s+value="1"/',
            $html
        );
        self::assertMatchesRegularExpression(
            '/name="end_all_day\[1\]"\s+value="0"/',
            $html
        );
        self::assertMatchesRegularExpression(
            '/name="end_all_day\[1\]"\s+value="1"/',
            $html
        );
        self::assertStringContainsString('custom-control custom-switch', $html);
        self::assertStringContainsString('name="newactive"', $html);
        self::assertStringContainsString('name="newend_all_day"', $html);
    }

    public function testAddCategoryPanelIsHiddenWithToggleControl(): void
    {
        $html = $this->buildTwig()->render(
            'calendar/default/admin/submit_category.html.twig',
            $this->baseContext()
        );

        self::assertStringContainsString('id="pc-add-category-btn"', $html);
        self::assertStringContainsString('data-pc-add-category-panel="1"', $html);
        self::assertStringContainsString('id="pc-add-category-panel"', $html);
        self::assertStringContainsString('pc-add-category-panel p-3 mb-3 d-none', $html);
        self::assertStringContainsString('toggleAddCategoryPanel', $html);
        self::assertStringContainsString('name="newname"', $html);
    }

    public function testProtectedCategoriesCannotBeDeletedButCustomCan(): void
    {
        $html = $this->buildTwig()->render(
            'calendar/default/admin/submit_category.html.twig',
            $this->baseContext()
        );

        self::assertStringNotContainsString('id="del_1"', $html);
        self::assertStringContainsString('id="del_5"', $html);
        self::assertStringContainsString('name="del[]"', $html);
        self::assertStringContainsString('value="5"', $html);
    }

    public function testEventRepeatRadiosShareNamePerCategory(): void
    {
        $html = $this->buildTwig()->render(
            'calendar/default/admin/submit_category.html.twig',
            $this->baseContext()
        );

        self::assertSame(3, substr_count($html, 'name="event_repeat[1]"'));
        self::assertSame(3, substr_count($html, 'name="event_repeat[5]"'));
        self::assertStringContainsString('name="newevent_repeat"', $html);
    }
}
