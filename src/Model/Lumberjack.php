<?php

namespace SilverStripe\Lumberjack\Model;

use Exception;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\CMS\Controllers\PageTreeController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldViewButton;
use SilverStripe\Forms\Tab;
use SilverStripe\Lumberjack\Forms\GridFieldConfig_Lumberjack;
use SilverStripe\Lumberjack\Forms\GridFieldSiteTreeViewButton;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * Class Lumberjack
 *
 * Add this classes to SiteTree classes which children should be hidden.
 *
 * @package silverstripe
 * @subpackage lumberjack
 *
 * @author Michael Strong <mstrong@silverstripe.org>
 *
 * @extends Extension<SiteTree&static>
 */
class Lumberjack extends Extension
{
    /**
     * Loops through subclasses of the owner (intended to be SiteTree) and checks if they've been hidden.
     *
     * @return array
     **/
    public function getExcludedSiteTreeClassNames()
    {
        $classes = array();
        $siteTreeClasses = $this->owner->allowedChildren();

        foreach ($siteTreeClasses as $class) {
            if (Config::inst()->get($class, 'show_in_sitetree') === false) {
                $classes[$class] = $class;
            }
        }

        $this->owner->extend('updateSiteTreeExcludedClassNames', $classes);

        return $classes;
    }

    /**
     * This is responsible for adding the child pages tab and gridfield.
     *
     * @param FieldList $fields
     */
    protected function updateCMSFields(FieldList $fields)
    {
        $excluded = $this->owner->getExcludedSiteTreeClassNames();
        if (!empty($excluded)) {
            $pages = $this->getLumberjackPagesForGridfield($excluded);
            $gridField = GridField::create(
                'ChildPages',
                $this->getLumberjackTitle(),
                $pages,
                $this->getLumberjackGridFieldConfig()
            );

            // Ensure correct link is used when gridfield is readonly
            $readonlyComponents = $gridField->getReadonlyComponents();
            $viewButtonIndex = array_search(GridFieldViewButton::class, $readonlyComponents);
            if ($viewButtonIndex !== false) {
                unset($readonlyComponents[$viewButtonIndex]);
            }
            $readonlyComponents[] = GridFieldSiteTreeViewButton::class;
            $gridField->setReadonlyComponents($readonlyComponents);

            $tab = Tab::create('ChildPages', $this->getLumberjackTitle(), $gridField);
            $fields->insertAfter('Main', $tab);
        }
    }

    /**
     * Return children in the stage site.
     *
     * @param bool $showAll Include all of the elements, even those not shown in the menus. Only applicable when
     *                      extension is applied to {@link SiteTree}.
     * @return DataList<SiteTree>
     */
    public function stageChildren($showAll = false)
    {
        $config = $this->owner->config();
        $hideFromHierarchy = $config->get('hide_from_hierarchy');
        $hideFromCMSTree = $config->get('hide_from_cms_tree');
        $baseClass = $this->owner->baseClass();

        $staged = $baseClass::get()
            ->filter('ParentID', (int)$this->owner->ID)
            ->exclude('ID', (int)$this->owner->ID);

        if ($hideFromHierarchy) {
            $staged = $staged->exclude('ClassName', $hideFromHierarchy);
        }

        if ($hideFromCMSTree && $this->owner->showingCMSTree()) {
            $staged = $staged->exclude('ClassName', $hideFromCMSTree);
        }

        if (!$showAll && DataObject::getSchema()->fieldSpec($this->owner, 'ShowInMenus')) {
            $staged = $staged->filter('ShowInMenus', 1);
        }

        $this->owner->extend("augmentStageChildren", $staged, $showAll);
        $staged = $this->excludeSiteTreeClassNames($staged);
        return $staged;
    }

    /**
     * @param mixed $includeDeleted @deprecated - this parameter is unused and will be removed in a future major release
     */
    protected function updateGetChildrenForTree(mixed $includeDeleted, SS_List &$children): void
    {
        $children = $this->excludeSiteTreeClassNames($children);
    }

    /**
     * Excludes any hidden owner subclasses. Note that the returned DataList will be a different
     * instance from the original.
     *
     * @param SS_List $list
     * @return SS_List<SiteTree>
     */
    protected function excludeSiteTreeClassNames($list)
    {
        $classNames = $this->owner->getExcludedSiteTreeClassNames();
        if ($this->shouldFilter() && count($classNames ?? [])) {
            // Filter the SiteTree
            $list = $list->exclude('ClassName', $classNames);
        }
        return $list;
    }

    /**
     * Return children in the live site, if it exists.
     *
     * @param bool $showAll              Include all of the elements, even those not shown in the menus. Only
     *                                   applicable when extension is applied to {@link SiteTree}.
     * @param bool $onlyDeletedFromStage Only return items that have been deleted from stage
     * @return DataList<SiteTree>
     * @throws Exception
     */
    public function liveChildren($showAll = false, $onlyDeletedFromStage = false)
    {
        if (!$this->owner->hasExtension(Versioned::class)) {
            throw new Exception('Hierarchy->liveChildren() only works with Versioned extension applied');
        }

        $config = $this->owner->config();
        $hideFromHierarchy = $config->get('hide_from_hierarchy');
        $hideFromCMSTree = $config->get('hide_from_cms_tree');
        $baseClass = $this->owner->baseClass();

        $children = $baseClass::get()
            ->filter('ParentID', (int)$this->owner->ID)
            ->exclude('ID', (int)$this->owner->ID)
            ->setDataQueryParam(array(
                'Versioned.mode' => $onlyDeletedFromStage ? 'stage_unique' : 'stage',
                'Versioned.stage' => 'Live'
            ));

        if ($hideFromHierarchy) {
            $children = $children->exclude('ClassName', $hideFromHierarchy);
        }

        if ($hideFromCMSTree && $this->owner->showingCMSTree()) {
            $children = $children->exclude('ClassName', $hideFromCMSTree);
        }

        if (!$showAll && DataObject::getSchema()->fieldSpec($this->owner, 'ShowInMenus')) {
            $children = $children->filter('ShowInMenus', 1);
        }
        $children = $this->excludeSiteTreeClassNames($children);

        return $children;
    }

    /**
     * This returns the title for the tab and GridField. This can be overwritten
     * in the owner class.
     *
     * @return string
     */
    protected function getLumberjackTitle()
    {
        if (method_exists($this->owner, 'getLumberjackTitle')) {
            return $this->owner->getLumberjackTitle();
        }

        return _t(__CLASS__ . '.TabTitle', 'Child Pages');
    }

    /**
     * This returns the gird field config for the lumberjack gridfield.
     *
     * @return GridFieldConfig_Lumberjack
     */
    protected function getLumberjackGridFieldConfig()
    {
        if (method_exists($this->owner, 'getLumberjackGridFieldConfig')) {
            return $this->owner->getLumberjackGridFieldConfig();
        }

        return GridFieldConfig_Lumberjack::create();
    }

    /**
     * Checks if we're on a controller where we should filter. ie. Are we loading the SiteTree?
     * NB: This only checks the current controller. See https://github.com/silverstripe/silverstripe-lumberjack/pull/60
     * for a discussion around this.
     *
     * @return bool
     */
    protected function shouldFilter()
    {
        $controller = Controller::curr();

        // The React tree view loads the page tree from PageTreeController, which is not a LeftAndMain.
        // Every action of PageTreeController returns tree data, so this method does not check the action.
        if ($controller instanceof PageTreeController) {
            return true;
        }

        // relevant only for CMS
        if (!($controller instanceof LeftAndMain)) {
            return false;
        }

        return in_array($controller->getAction(), [
            'index', 'show', 'treeview', 'listview', 'getsubtree'
        ]);
    }

    /**
     * Returns list of pages for the CMS gridfield
     *
     * This also allows the owner class to override this method, e.g. to provide custom ordering.
     *
     * @var array $excluded     List of class names excluded from the SiteTree
     * @return DataList<SiteTree>
     */
    public function getLumberjackPagesForGridfield($excluded = array())
    {
        if (method_exists($this->owner, 'getLumberjackPagesForGridfield')) {
            return $this->owner->getLumberjackPagesForGridfield($excluded);
        }

        return SiteTree::get()->filter([
            'ParentID' => $this->owner->ID,
            'ClassName' => $excluded,
        ]);
    }
}
