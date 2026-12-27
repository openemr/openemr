<?php

/**
 * Rules editor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF\Controller;

use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LBF\BandLockException;
use OpenEMR\Services\LBF\BandOverlapException;
use OpenEMR\Services\LBF\Bootstrap;
use OpenEMR\Services\LBF\InvertedBoundsException;
use OpenEMR\Services\LBF\LayoutCatalog;
use OpenEMR\Services\LBF\RequestFields;
use OpenEMR\Services\LBF\RuleNotFoundException;
use OpenEMR\Services\LBF\ScreenAccess;
use OpenEMR\Services\LBF\StatementRepository;
use OpenEMR\Services\LBF\Values;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminController
{
    private readonly ScreenAccess $access;

    /**
     * @param Bootstrap         $bootstrap Module Twig and public URL helper.
     * @param ScreenAccess|null $access    Permission and token checks, or the real ones when omitted.
     */
    public function __construct(
        private readonly Bootstrap $bootstrap,
        ?ScreenAccess $access = null,
    ) {
        $this->access = $access ?? new ScreenAccess();
    }

    /**
     * Render the rules editor. A field that is not text is a 400.
     */
    public function run(Request $request): void
    {
        try {
            $this->handle($request);
        } catch (BadRequestException) {
            $this->sendPage($this->bootstrap->getTwig()->render('error/400.html.twig', [
                'statusCode' => 400,
                'errorMessage' => xl('The form was not submitted as text.'),
            ]), 400);
        }
    }

    /**
     * Render the rules editor and handle save, enable, and paragraph-field posts.
     */
    public function handle(Request $request): void
    {
        if (!$this->access->allows('admin', 'super')) {
            $this->sendPage(xl('Access Denied'), 403);
            return;
        }
        if ($request->isMethod('POST') && !$this->access->csrfValid(INPUT_POST)) {
            $this->sendPage(xl('Invalid CSRF token'), 403);
            return;
        }

        $twig = $this->bootstrap->getTwig();

        $catalog = new LayoutCatalog();
        $repo = new StatementRepository();
        $layouts = $catalog->listLbfForms();

        $message = '';
        $error = '';
        $notice = '';
        $postedFormId = $this->stringParam($request, 'form_id');
        $activeIds = [];
        foreach ($layouts as $layout) {
            $activeIds[] = $layout['form_id'];
        }
        $formId = self::mutationFormId($postedFormId, $activeIds);
        if ($postedFormId !== '' && $formId === '') {
            $error = xl('Invalid form.');
        }
        $edit = null;

        if ($request->isMethod('POST')) {
            try {
                CsrfUtils::checkCsrfInput(INPUT_POST);
                $csrfOk = true;
            } catch (CsrfInvalidException) {
                $csrfOk = false;
                $error = xl('Invalid CSRF token');
            }
            if ($csrfOk && $error === '') {
                $action = $this->stringParam($request, 'action');
                if ($action === 'paragraph' && $formId !== '') {
                    try {
                        $catalog->saveParagraphField($formId, $this->stringParam($request, 'paragraph_field_id'));
                        $message = xl('Paragraph field saved.');
                        $notice = 'paragraph';
                    } catch (\InvalidArgumentException) {
                        $error = xl('Choose a textarea on this layout.');
                    } catch (\RuntimeException $failure) {
                        if ($failure->getMessage() !== 'The layout could not be locked.') {
                            throw $failure;
                        }
                        $error = xl('The layout could not be saved. Try again.');
                    }
                } elseif ($action === 'ensure_paragraph' && $formId !== '') {
                    try {
                        $catalog->ensureParagraphField($formId);
                        $message = xl('Paragraph field added.');
                        $notice = 'added';
                    } catch (\InvalidArgumentException) {
                        $error = xl('This layout already has a paragraph field that is not a textarea.');
                    } catch (\RuntimeException $failure) {
                        if ($failure->getMessage() !== 'The layout could not be locked.') {
                            throw $failure;
                        }
                        $error = xl('The layout could not be saved. Try again.');
                    }
                } elseif ($action === 'toggle' && $formId !== '') {
                    $rid = Values::asInt($this->stringParam($request, 'rule_id'));
                    $enabled = Values::asInt($this->stringParam($request, 'enabled')) === 1;
                    try {
                        $repo->setEnabled($rid, $enabled);
                        $message = $enabled ? xl('Rule enabled.') : xl('Rule disabled.');
                        $notice = $enabled ? 'enabled' : 'disabled';
                    } catch (InvertedBoundsException) {
                        $error = xl('Minimum must be less than or equal to maximum.');
                    } catch (BandOverlapException) {
                        $error = xl('This numeric range overlaps another band on the same field.');
                    } catch (BandLockException) {
                        $error = xl('Could not save the rule. Another save is in progress.');
                    } catch (RuleNotFoundException) {
                        $error = xl('That rule was deleted.');
                    } catch (\InvalidArgumentException $exception) {
                        $error = match ($exception->getMessage()) {
                            'Source field is not stored on this layout.',
                            'Second source field is not stored on this layout.' => xl('Choose a field that is stored on this layout.'),
                            'Source field is not on this layout.',
                            'Second source field is not on this layout.',
                            'Form is not an active LBF layout.' => xl('That field is no longer on this layout.'),
                            default => xl('Could not save the rule.'),
                        };
                    }
                } elseif ($action === 'save' && $formId !== '') {
                    $data = [
                        'form_id' => $formId,
                        'source_field_id' => $this->stringParam($request, 'source_field_id'),
                        'source_field_id_2' => $this->stringParam($request, 'source_field_id_2'),
                        'op' => $this->stringParam($request, 'op') !== ''
                            ? $this->stringParam($request, 'op')
                            : 'band',
                        'min_value' => $this->stringParam($request, 'min_value'),
                        'max_value' => $this->stringParam($request, 'max_value'),
                        'min_inclusive' => $request->request->has('min_inclusive') ? 1 : 0,
                        'max_inclusive' => $request->request->has('max_inclusive') ? 1 : 0,
                        'match_token' => $this->stringParam($request, 'match_token'),
                        'statement_text' => $this->stringParam($request, 'statement_text'),
                        'seq' => Values::asInt($this->stringParam($request, 'seq')),
                        'enabled' => $request->request->has('enabled') ? 1 : 0,
                    ];
                    try {
                        $id = Values::asInt($this->stringParam($request, 'rule_id'));
                        $repo->saveRule($data, $id > 0 ? $id : null);
                        $message = xl('Rule saved.');
                        $notice = 'rule';
                    } catch (InvertedBoundsException) {
                        $error = xl('Minimum must be less than or equal to maximum.');
                        $edit = $data;
                        $edit['id'] = Values::asInt($this->stringParam($request, 'rule_id'));
                    } catch (BandOverlapException) {
                        $error = xl('This numeric range overlaps another band on the same field.');
                        $edit = $data;
                        $edit['id'] = Values::asInt($this->stringParam($request, 'rule_id'));
                    } catch (BandLockException) {
                        $error = xl('Could not save the rule. Another save is in progress.');
                        $edit = $data;
                        $edit['id'] = Values::asInt($this->stringParam($request, 'rule_id'));
                    } catch (RuleNotFoundException) {
                        $error = xl('That rule was deleted.');
                    } catch (\InvalidArgumentException $exception) {
                        $error = match ($exception->getMessage()) {
                            'A ratio rule needs a second field.' => xl('A ratio rule needs a second field.'),
                            'A bound must be a number.' => xl('Enter a number, or leave the bound empty.'),
                            'Match token must be 255 characters or fewer.' => xl('Tokens must be 255 characters or fewer.'),
                            'Source field is not stored on this layout.',
                            'Second source field is not stored on this layout.' => xl('Choose a field that is stored on this layout.'),
                            default => xl('Could not save the rule.'),
                        };
                        $edit = $data;
                        $edit['id'] = Values::asInt($this->stringParam($request, 'rule_id'));
                    }
                }
            }
        }

        if ($request->isMethod('POST') && $notice !== '' && $error === '') {
            $this->redirectAfterChange($formId, $notice);
        }

        // Empty or retired posted form_id is display-only. Do not pick another
        // layout until POST mutations have run, or paragraph/save writes the
        // first active LBF.
        if ($formId === '' && $edit === null) {
            foreach ($repo->formIdsWithRules() as $withRulesId) {
                if (in_array($withRulesId, $activeIds, true)) {
                    $formId = $withRulesId;
                    break;
                }
            }
            if ($formId === '' && $layouts !== []) {
                $formId = $layouts[0]['form_id'];
            }
        }
        $fields = $formId !== '' ? $catalog->fieldMeta($formId) : [];
        $fields = array_filter(
            $fields,
            static fn (array $field): bool => LayoutCatalog::storesInLayout($field['source'])
        );

        if ($request->isMethod('GET') && $request->query->has('edit')) {
            $edit = $repo->getRule(Values::asInt($this->stringParam($request, 'edit')));
        }

        $rules = $formId !== '' ? $repo->rulesForForm($formId, false) : [];
        $nextSeq = 10;
        foreach ($rules as $rule) {
            $nextSeq = max($nextSeq, Values::rowInt($rule, 'seq') + 10);
        }

        $paragraphField = $formId !== '' ? $catalog->paragraphField($formId) : '';
        $bandRules = [];
        foreach ($rules as $rule) {
            if (Values::rowString($rule, 'op') !== 'band') {
                continue;
            }
            $bandRules[] = [
                'id' => Values::rowInt($rule, 'id'),
                'source_field_id' => Values::rowString($rule, 'source_field_id'),
                'source_field_id_2' => Values::rowString($rule, 'source_field_id_2'),
                'min_value' => $rule['min_value'] ?? null,
                'max_value' => $rule['max_value'] ?? null,
                'min_inclusive' => Values::rowInt($rule, 'min_inclusive'),
                'max_inclusive' => Values::rowInt($rule, 'max_inclusive'),
                'match_token' => Values::rowString($rule, 'match_token'),
                'enabled' => Values::rowInt($rule, 'enabled'),
            ];
        }

        if ($message === '' && $error === '') {
            $message = self::noticeText($this->stringParam($request, 'notice'));
        }

        $this->sendPage($twig->render('admin.html.twig', [
            'layouts' => $layouts,
            'form_id' => $formId,
            'fields' => $fields,
            'rules' => $rules,
            'edit' => $edit,
            'paragraphField' => $paragraphField,
            'nextSeq' => $nextSeq,
            'bandRules' => $bandRules,
            'message' => $message,
            'error' => $error,
            'canAdmin' => true,
            'activeTab' => 'rules',
            'postUrl' => $this->bootstrap->pageUrl('admin'),
            'generateUrl' => $this->bootstrap->pageUrl('generate'),
            'adminUrl' => $this->bootstrap->pageUrl('admin'),
            'assetBase' => $this->bootstrap->getPublicUrl(),
            'cssUrl' => $this->bootstrap->getStylesheetUrl(),
            'assetVersion' => OEGlobalsBag::getInstance()->getString('v_js_includes'),
        ]));
    }

    /**
     * Send one rendered page. The status is the HTTP status.
     */
    private function sendPage(string $html, int $status = 200): void
    {
        (new Response($html, $status))->send();
    }

    /**
     * Editor address after a successful change. A reload of this address
     * does not submit the form again.
     */
    public static function editorLocation(string $pageUrl, string $formId, string $notice): string
    {
        $url = $pageUrl;
        if ($formId !== '') {
            $url .= '&form_id=' . rawurlencode($formId);
        }
        if ($notice !== '') {
            $url .= '&notice=' . rawurlencode($notice);
        }

        return $url;
    }

    /**
     * Confirmation for a redirected editor. An unknown notice is blank.
     */
    public static function noticeText(string $notice): string
    {
        return match ($notice) {
            'rule' => xl('Rule saved.'),
            'paragraph' => xl('Paragraph field saved.'),
            'added' => xl('Paragraph field added.'),
            'enabled' => xl('Rule enabled.'),
            'disabled' => xl('Rule disabled.'),
            default => '',
        };
    }

    /**
     * Leave the POST. The editor opens on the layout that was just saved.
     */
    private function redirectAfterChange(string $formId, string $notice): never
    {
        $url = self::editorLocation($this->bootstrap->pageUrl('admin'), $formId, $notice);
        header('Location: ' . $url, true, 302);
        exit;
    }

    /**
     * Posted form_id if it is an active LBF, otherwise empty.
     *
     * @param list<string> $activeIds
     */
    public static function mutationFormId(string $postedFormId, array $activeIds): string
    {
        if ($postedFormId !== '' && in_array($postedFormId, $activeIds, true)) {
            return $postedFormId;
        }
        return '';
    }

    /**
     * First matching POST or GET string for $key.
     */
    private function stringParam(Request $request, string $key): string
    {
        return RequestFields::string($request, $key);
    }
}
