<?php

/**
 * Controller for the document category tree
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Documents\Categories;

use CategoryTree;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\TreeMenu\TreeMenu;
use OpenEMR\Common\TreeMenu\TreeMenuDhtml;
use OpenEMR\Common\TreeMenu\TreeNode;
use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\CodeTypesService;

class DocumentCategoryController extends Controller
{
    public $document_categories;
    public $tree;
    public $link;
    public $_last_node;

    public function __construct()
    {
        parent::__construct();
        $this->document_categories = [];
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . ($_SERVER['QUERY_STRING'] ?? ''));
        $this->assign("CURRENT_ACTION", OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=document_category&");
        $this->link = OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=document_category&";
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $this->assign("V_JS_INCLUDES", OEGlobalsBag::getInstance()->get('v_js_includes'));

        $t = new CategoryTree(1);
        $this->tree = $t;
    }

    public function default_action(): string
    {
        return $this->list_action();
    }

    public function list_action(): string
    {
        $icon         = 'folder.gif';
        $expandedIcon = 'folder-expanded.gif';
        $menu  = new TreeMenu();
        $this->_last_node = null;
        $rnode = $this->arrayRecurse($this->tree->tree);

        if ($rnode instanceof TreeNode) {
            $menu->addItem($rnode);
        }
        $treeMenu = new TreeMenuDhtml($menu, ['images' => 'public/images', 'defaultClass' => 'treeMenuDefault']);
        $this->assign("tree_html", $treeMenu->toHTML());
        $this->assign('add_node', (($this->getTemplateVars('add_node') ?? false) == true));
        $this->assign('edit_node', (($this->getTemplateVars('edit_node') ?? false) == true));

        return $this->twig->render("document_categories/" . $this->template_mod . "_list.html.twig", $this->getTemplateVars());
    }

    public function add_node_action($parent_is): string
    {
        $info = $this->tree->get_node_info($parent_is);
        $this->assign("parent_name", $this->tree->get_node_name($parent_is));
        $this->assign("parent_is", $parent_is);
        $this->assign("add_node", true);
        $this->assign("edit_node", false);
        $this->assign("VALUE", '');
    // Access control defaults to that of the parent.
        $this->assign("ACO_OPTIONS", "<option value=''></option>" . AclExtended::genAcoHtmlOptions($info['aco_spec']));
        $this->assign("CODES", ""); // empty value here
        $this->assign("CODE_TEXT", ""); // empty value here
        return $this->list_action();
    }

    public function add_node_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        $name = $_POST['name'];
        $parent_is = $_POST['parent_is'];
        $parent_name = $this->tree->get_node_name($parent_is);
        $this->tree->add_node($parent_is, $name, $_POST['value'], $_POST['aco_spec'], $_POST['codes']);
        $trans_message = xlt('Sub-category') . " '" . text(xl_document_category($name)) . "' " . xlt('successfully added to category,') . " '" . text($parent_name) . "'";
        $this->assign("message", $trans_message);
        $this->_state = false;
        return $this->list_action();
    }

    public function edit_node_action($parent_is): string
    {
        $info = $this->tree->get_node_info($parent_is);
        $this->assign("parent_is", $parent_is);
        $this->assign("NAME", $this->tree->get_node_name($parent_is));
        $this->assign("VALUE", $info['value']);
        $this->assign("ACO_OPTIONS", "<option value=''></option>" . AclExtended::genAcoHtmlOptions($info['aco_spec']));
        $this->assign("add_node", false);
        $this->assign("edit_node", true);
        $this->assign("CODES", $info['codes'] ?? '');

        if (!empty($info['codes'])) {
            $codeTypeService = new CodeTypesService();
            $description = $codeTypeService->lookup_code_description($info['codes']);
            $this->assign('CODE_TEXT', $description ?? "");
        } else {
            $this->assign('CODE_TEXT', "");
        }
        return $this->list_action();
    }

    public function edit_node_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        $parent_is = $_POST['parent_is'];
        $this->tree->edit_node($parent_is, $_POST['name'], $_POST['value'], $_POST['aco_spec'], $_POST['codes']);
        $trans_message = xlt('Category changed.');
        $this->assign("message", $trans_message);
        $this->_state = false;
        return $this->list_action();
    }

    public function delete_node_action_process($id)
    {
        if ($_POST['process'] != "true") {
            return;
        }

        $category_name = $this->tree->get_node_name($id);
        $category_info = $this->tree->get_node_info($id);
        $parent_name = $this->tree->get_node_name($category_info['parent']);

        if ($parent_name != false && $parent_name != '') {
            $this->tree->delete_node($id);
                $trans_message = xlt('Category') . " '" . text($category_name) . "' " . xlt('had been successfully deleted. Any sub-categories if present were moved below') . " '" . text($parent_name) . "'<br />";
            $this->assign("message", $trans_message);

            if (is_numeric($id)) {
                $sql = "UPDATE categories_to_documents set category_id = '" . $category_info['parent'] . "' where category_id = '" . $id . "'";
                $this->tree->_db->Execute($sql);
            }
        } else {
                $trans_message = xlt('Category') . " '" . text($category_name) . "' " . xlt('is a root node and can not be deleted.') . "<br />";
            $this->assign("message", $trans_message);
        }

        $this->_state = false;

        return $this->list_action();
    }

    /**
     * Tree node link to add a child under category $id. CategoryTreeMenu.js
     * derives the edit and delete links from it.
     */
    private function nodeLink(int|string $id): string
    {
        return $this->link('add_node', true, ['parent_id' => $id]);
    }

    private function &arrayRecurse($array)
    {
        if (!is_array($array)) {
            $array = [];
        }

        $node = &$this->_last_node;
        $icon = 'folder.gif';
        $expandedIcon = 'folder-expanded.gif';
        foreach ($array as $id => $ar) {
            if (is_array($ar) || !empty($id)) {
                if ($node == null) {
                    $rnode = new TreeNode(['text' => $this->tree->get_node_name($id), 'link' => $this->nodeLink($id), 'icon' => $icon, 'expandedIcon' => $expandedIcon, 'expanded' => false]);
                    $this->_last_node = &$rnode;
                    $node = &$rnode;
                } else {
                    $this->_last_node = &$node->addItem(new TreeNode(['text' => $this->tree->get_node_name($id), 'link' => $this->nodeLink($id), 'icon' => $icon, 'expandedIcon' => $expandedIcon]));
                }

                if (is_array($ar)) {
                    $this->arrayRecurse($ar);
                }
            } else {
                if ($id === 0 && !empty($ar)) {
                    $info = $this->tree->get_node_info($id);
                    $node->addItem(new TreeNode(['text' => $info['value'], 'link' => $this->nodeLink($id), 'icon' => $icon, 'expandedIcon' => $expandedIcon]));
                } else {
                    //there is a third case that is implicit here when title === 0 and $ar is empty, in that case we do not want to do anything
                    //this conditional tree could be more efficient but working with trees makes my head hurt, TODO
                    if ($id !== 0 && is_object($node)) {
                        $node->addItem(new TreeNode(['text' => $this->tree->get_node_name($id), 'link' => $this->nodeLink($id), 'icon' => $icon, 'expandedIcon' => $expandedIcon]));
                    }
                }
            }
        }

        return $node;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(DocumentCategoryController::class, 'C_DocumentCategory');
