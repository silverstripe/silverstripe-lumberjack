<?php

namespace SilverStripe\Lumberjack\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Lumberjack\Tests\Stub\SiteTree\LumberjackHiddenStub;
use SilverStripe\Lumberjack\Tests\Stub\SiteTree\LumberjackShownStub;
use SilverStripe\Lumberjack\Tests\Stub\SiteTree\LumberjackStub;
use SilverStripe\ORM\Hierarchy\Hierarchy;

class LumberjackPageTreeTest extends FunctionalTest
{
    protected static $fixture_file = 'fixtures.yml';

    protected static $extra_dataobjects = [
        LumberjackStub::class,
        LumberjackHiddenStub::class,
        LumberjackShownStub::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Hierarchy never clears its static caches of tree children, so these caches keep values from the fixtures of
        // earlier tests.
        foreach (['children_for_tree_ids_cache', 'children_for_tree_obj_cache'] as $property) {
            (new ReflectionProperty(Hierarchy::class, $property))->setValue(null, []);
        }
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
    }

    public static function provideTreeChildrenMethod(): array
    {
        return [
            'default method' => ['getChildrenForTree'],
            'legacy method' => ['AllChildrenIncludingDeleted'],
        ];
    }

    #[DataProvider('provideTreeChildrenMethod')]
    public function testApiReadChildrenLeavesOutHiddenChildren(string $childrenMethod): void
    {
        Config::modify()->set(SiteTree::class, 'tree_children_method', $childrenMethod);
        $holderID = $this->idFromFixture(LumberjackStub::class, 'holder');

        $nodes = $this->getJson('admin/pages/tree/children/' . $holderID)['nodes'];

        $this->assertSame(
            [$this->idFromFixture(LumberjackShownStub::class, 'shownChild')],
            array_column($nodes, 'id')
        );
    }

    public function testApiReadCountsOnlyTheChildrenInTheTree(): void
    {
        $holderID = $this->idFromFixture(LumberjackStub::class, 'holder');
        $hiddenOnlyHolderID = $this->idFromFixture(LumberjackStub::class, 'hiddenOnlyHolder');

        $this->assertTrue($this->getJson('admin/pages/tree/' . $holderID)['node']['hasChildren']);
        $this->assertFalse($this->getJson('admin/pages/tree/' . $hiddenOnlyHolderID)['node']['hasChildren']);
    }

    private function getJson(string $url): array
    {
        $response = $this->get($url, null, ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        return json_decode($response->getBody(), true);
    }
}
