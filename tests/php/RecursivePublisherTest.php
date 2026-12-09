<?php

namespace SilverStripe\Versioned\Tests;

use BadMethodCallException;
use LogicException;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\State\FixtureTestState;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\ChangeSetItem;
use SilverStripe\Versioned\RecursivePublishable;
use SilverStripe\Versioned\RecursivePublisher;
use SilverStripe\Versioned\Tests\RecursivePublisherTest\AfterPublishExtension;
use SilverStripe\Versioned\Tests\RecursivePublisherTest\ChangeSetItemHookExtension;
use SilverStripe\Versioned\Tests\RecursivePublisherTest\UpdateChangeTypeExtension;
use SilverStripe\Versioned\Tests\VersionedCascadeDeletesTest\ChildObject;
use SilverStripe\Versioned\Tests\VersionedCascadeDeletesTest\GrandChildObject;
use SilverStripe\Versioned\Tests\VersionedCascadeDeletesTest\ParentObject;
use SilverStripe\Versioned\Tests\VersionedCascadeDeletesTest\RelatedObject;
use SilverStripe\Versioned\Tests\VersionedManyManyThroughListTest\VersionedItem;
use SilverStripe\Versioned\Tests\VersionedManyManyThroughListTest\VersionedJoinObject;
use SilverStripe\Versioned\Tests\VersionedManyManyThroughListTest\VersionedObject;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\Attachment;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\Banner;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\CustomRelation;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\Image;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\OwnedByUnversioned;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\Related;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\RelatedMany;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\Subclass;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\TestObject;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\TestPage;
use SilverStripe\Versioned\Tests\VersionedOwnershipTest\UnversionedOwner;
use SilverStripe\Versioned\Versioned;

/**
 * Tests the RecursivePublisher service. Records are published through publishRecursive() with
 * the create_inferred_changesets switch off.
 */
class RecursivePublisherTest extends SapphireTest
{
    protected static $fixture_file = [
        'VersionedOwnershipTest.yml',
        'VersionedCascadeDeletesTest.yml',
        'VersionedManyManyThroughListTest.yml',
    ];

    protected static $extra_dataobjects = [
        TestObject::class,
        Subclass::class,
        Related::class,
        Attachment::class,
        RelatedMany::class,
        TestPage::class,
        Banner::class,
        Image::class,
        CustomRelation::class,
        UnversionedOwner::class,
        OwnedByUnversioned::class,
        ParentObject::class,
        ChildObject::class,
        GrandChildObject::class,
        RelatedObject::class,
        VersionedItem::class,
        VersionedJoinObject::class,
        VersionedObject::class,
    ];

    protected static $required_extensions = [
        RecursivePublisher::class => [UpdateChangeTypeExtension::class, AfterPublishExtension::class],
        ChangeSetItem::class => [ChangeSetItemHookExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        DataObject::reset();
        Versioned::set_stage(Versioned::DRAFT);
        UpdateChangeTypeExtension::reset();
        AfterPublishExtension::reset();
        ChangeSetItemHookExtension::$calls = 0;
        Config::modify()->set(RecursivePublishable::class, 'create_inferred_changesets', false);

        // Automatically publish any object named *_published
        /** @var FixtureTestState $state */
        $state = static::$state->getStateByName('fixtures');
        foreach ($state->getFixtureFactory(static::class)->getFixtures() as $class => $fixtures) {
            foreach ($fixtures as $name => $id) {
                if (stripos($name ?? '', '_published') !== false) {
                    /** @var Versioned|DataObject $object */
                    $object = DataObject::get($class)->byID($id);
                    $object->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
                }
            }
        }
        DBDatetime::set_mock_now('2020-01-01 12:00:00');
    }

    protected function tearDown(): void
    {
        DataObject::reset();
        parent::tearDown();
    }

    public function testPublishFirstPublishNested(): void
    {
        $related = $this->objFromFixture(Related::class, 'related1');
        $parent = new Subclass();
        $parent->Title = 'New Parent';
        $parent->RelatedID = $related->ID;
        $parent->write();
        $banner = new RelatedMany();
        $banner->Title = 'New Banner';
        $banner->PageID = $parent->ID;
        $banner->write();
        $attachment = $this->objFromFixture(Attachment::class, 'attachment1');
        $this->assertNotInstanceOf(DataObject::class, $this->getLive($parent));

        $this->publish($parent);

        $this->assertSame('New Parent', $this->getLive($parent)->Title);
        $this->assertSame('New Banner', $this->getLive($banner)->Title);
        $this->assertSame('Related 1', $this->getLive($related)->Title);
        $this->assertSame('Attachment 1', $this->getLive($attachment)->Title);
    }

    public function testPublishDeepNestedModified(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass2_published');
        $related = $this->objFromFixture(Related::class, 'related2_published');
        $attachment3 = $this->objFromFixture(Attachment::class, 'attachment3_published');
        $attachment4 = $this->objFromFixture(Attachment::class, 'attachment4_published');
        $banner = $this->objFromFixture(RelatedMany::class, 'relatedmany4_published');
        $attachment3->Title = 'Attachment 3 changed';
        $attachment3->write();
        $before = $this->getLiveVersions([$parent, $related, $attachment3, $attachment4, $banner]);

        $this->publish($parent);

        $after = $this->getLiveVersions([$parent, $related, $attachment3, $attachment4, $banner]);
        $this->assertSame('Attachment 3 changed', $this->getLive($attachment3)->Title);
        $this->assertGreaterThan($before[0], $after[2]);
        $this->assertSame([$before[0], $before[1], $before[3], $before[4]], [$after[0], $after[1], $after[3], $after[4]]);
    }

    public function testPublishHasOneChainModified(): void
    {
        $page = $this->objFromFixture(TestPage::class, 'page1_published');
        $banner = $this->objFromFixture(Banner::class, 'banner1_published');
        $image = $this->objFromFixture(Image::class, 'image1_published');
        $image->Title = 'Image 1 changed';
        $image->write();
        $before = $this->getLiveVersions([$page, $banner, $image]);

        $this->publish($page);

        $after = $this->getLiveVersions([$page, $banner, $image]);
        $this->assertSame('Image 1 changed', $this->getLive($image)->Title);
        $this->assertGreaterThan($before[2], $after[2]);
        $this->assertSame([$before[0], $before[1]], [$after[0], $after[1]]);
    }

    public function testPublishOwnerOnlyModified(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass2_published');
        $owned = [
            $this->objFromFixture(Related::class, 'related2_published'),
            $this->objFromFixture(Attachment::class, 'attachment3_published'),
            $this->objFromFixture(RelatedMany::class, 'relatedmany4_published'),
        ];
        $parent->Title = 'Subclass 2 changed';
        $parent->write();
        $before = $this->getLiveVersions([$parent, ...$owned]);

        $this->publish($parent);

        $after = $this->getLiveVersions([$parent, ...$owned]);
        $this->assertSame('Subclass 2 changed', $this->getLive($parent)->Title);
        $this->assertGreaterThan($before[0], $after[0]);
        $this->assertSame(array_slice($before, 1), array_slice($after, 1));
    }

    public function testPublishNothingChanged(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass2_published');
        $records = [
            $parent,
            $this->objFromFixture(Related::class, 'related2_published'),
            $this->objFromFixture(Attachment::class, 'attachment3_published'),
            $this->objFromFixture(RelatedMany::class, 'relatedmany4_published'),
        ];
        $before = $this->getLiveVersions($records);

        $this->publish($parent);

        $this->assertSame($before, $this->getLiveVersions($records));
    }

    public function testPublishOwnedModifiedAddedDeleted(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $banner1 = $this->objFromFixture(RelatedMany::class, 'relatedmany1_published');
        $banner2 = $this->objFromFixture(RelatedMany::class, 'relatedmany2_published');
        $banner3 = $this->objFromFixture(RelatedMany::class, 'relatedmany3');
        $banner1->Title = 'Renamed Banner 1';
        $banner1->write();
        $banner2ID = $banner2->ID;
        $banner2->delete();
        $banner4 = new RelatedMany();
        $banner4->Title = 'New Banner';
        $parent->Banners()->add($banner4);
        $this->assertSame((int) $parent->ID, (int) $this->getLive($banner2, $banner2ID)->PageID);

        $this->publish($parent);

        $this->assertSame('Renamed Banner 1', $this->getLive($banner1)->Title);
        $this->assertSame(0, (int) $this->getLive($banner2, $banner2ID)->PageID);
        $this->assertSame('Related Many 3', $this->getLive($banner3)->Title);
        $this->assertSame('New Banner', $this->getLive($banner4)->Title);
    }

    public function testPublishOnlyOwnedDeleted(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass2_published');
        $banner = $this->objFromFixture(RelatedMany::class, 'relatedmany4_published');
        $related = $this->objFromFixture(Related::class, 'related2_published');
        $bannerID = $banner->ID;
        $banner->delete();
        $before = $this->getLiveVersions([$parent, $related]);

        $this->publish($parent);

        $this->assertSame(0, (int) $this->getLive($banner, $bannerID)->PageID);
        $this->assertSame($before, $this->getLiveVersions([$parent, $related]));
    }

    public function testPublishCascadeDeletes(): void
    {
        $parent = $this->objFromFixture(ParentObject::class, 'parent1');
        $child = $this->objFromFixture(ChildObject::class, 'child1');
        $grandchild = $this->objFromFixture(GrandChildObject::class, 'grandchild1');
        $this->publish($parent);
        $this->assertInstanceOf(DataObject::class, $this->getLive($child));
        $this->assertInstanceOf(DataObject::class, $this->getLive($grandchild));
        $childID = $child->ID;
        $grandchildID = $grandchild->ID;

        // Deleting a child on draft also removes its cascade-deleted records from draft
        $child->delete();
        $this->publish($parent);

        $this->assertInstanceOf(DataObject::class, $this->getLive($parent));
        $this->assertNotInstanceOf(DataObject::class, $this->getLive($child, $childID));
        $this->assertNotInstanceOf(DataObject::class, $this->getLive($grandchild, $grandchildID));
    }

    public function testPublishUnversionedInChain(): void
    {
        $unversioned = $this->objFromFixture(UnversionedOwner::class, 'unversioned1');
        $book1 = $this->objFromFixture(OwnedByUnversioned::class, 'book1');
        $book3 = $this->objFromFixture(OwnedByUnversioned::class, 'book3_published');
        $book3ID = $book3->ID;
        $book3->delete();

        $this->publish($unversioned);

        $this->assertSame('Book 1', $this->getLive($book1)->Title);
        $this->assertSame(0, (int) $this->getLive($book3, $book3ID)->ParentID);
    }

    public function testPublishManyManyThrough(): void
    {
        $parent = $this->objFromFixture(VersionedObject::class, 'parent1');
        $this->publish($parent);
        $item = $parent->Items()->filter(['Title' => 'versioned item 1'])->first();
        $join = $item->getJoin();

        $item->Title = 'new versioned item 1';
        $join->Title = 'new versioned join 1';
        $item->write(false, false, false, true);
        $parent->Title = 'new versioned title';
        $parent->write();
        $this->publish($parent);

        $this->assertSame('new versioned title', $this->getLive($parent)->Title);
        $this->assertSame('new versioned item 1', $this->getLive($item)->Title);
        $this->assertSame('new versioned join 1', $this->getLive($join)->Title);
    }

    public function testPublishRollsBackOnFailure(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $banner = $this->objFromFixture(RelatedMany::class, 'relatedmany1_published');
        $parent->Title = 'Subclass 1 changed';
        $parent->write();
        $banner->Title = 'Banner changed';
        $banner->write();
        $before = $this->getLiveVersions([$parent, $banner]);
        UpdateChangeTypeExtension::$callback = function (string $type, string $class, int $id, bool $isRoot) {
            if (!$isRoot) {
                throw new RuntimeException('Hook failure');
            }
            return $type;
        };

        $thrown = false;
        try {
            RecursivePublisher::singleton()->publish($parent);
        } catch (RuntimeException $e) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
        $this->assertSame($before, $this->getLiveVersions([$parent, $banner]));
        $this->assertSame('Subclass 1', $this->getLive($parent)->Title);
        $this->assertSame('Related Many 1', $this->getLive($banner)->Title);
        $this->assertSame([], AfterPublishExtension::$calls);
    }

    public function testPublishAfterPublishHook(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $banner = $this->objFromFixture(RelatedMany::class, 'relatedmany1_published');
        $parent->Title = 'Subclass 1 changed';
        $parent->write();
        $transactionDepth = DB::get_conn()->transactionDepth();

        $this->publish($parent);

        $this->assertCount(1, AfterPublishExtension::$calls);
        $call = AfterPublishExtension::$calls[0];
        $this->assertSame($parent, $call['root']);
        $this->assertSame($transactionDepth, $call['transactionDepth']);
        $changeTypes = $this->getHookChangeTypes($call['changes']);
        $this->assertSame($this->getRecordKey($parent), array_key_first($changeTypes));
        $this->assertSame(RecursivePublisher::CHANGE_MODIFIED, $changeTypes[$this->getRecordKey($parent)]);
        $this->assertSame(RecursivePublisher::CHANGE_NONE, $changeTypes[$this->getRecordKey($banner)]);
    }

    public function testPublishAfterPublishHookCreated(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $newBanner = new RelatedMany();
        $newBanner->Title = 'New Banner';
        $parent->Banners()->add($newBanner);

        $this->publish($parent);

        $this->assertCount(1, AfterPublishExtension::$calls);
        $changeTypes = $this->getHookChangeTypes(AfterPublishExtension::$calls[0]['changes']);
        $this->assertSame(RecursivePublisher::CHANGE_CREATED, $changeTypes[$this->getRecordKey($newBanner)]);
    }

    public function testPublishAfterPublishHookRootDeleted(): void
    {
        $parent = $this->objFromFixture(ParentObject::class, 'parent1');
        $this->publish($parent);
        $liveParent = $this->getLive($parent);
        $parent->delete();
        AfterPublishExtension::reset();

        RecursivePublisher::singleton()->publish($liveParent);

        $this->assertCount(1, AfterPublishExtension::$calls);
        $changeTypes = $this->getHookChangeTypes(AfterPublishExtension::$calls[0]['changes']);
        $this->assertSame(RecursivePublisher::CHANGE_DELETED, $changeTypes[$this->getRecordKey($liveParent)]);
    }

    public function testPublishCampaignDoesNotRunHooks(): void
    {
        $this->logInWithPermission('ADMIN');
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $parent->Title = 'Subclass 1 changed';
        $parent->write();
        $changeSet = ChangeSet::create();
        $changeSet->Name = 'Test campaign';
        $changeSet->IsInferred = false;
        $changeSet->write();
        $changeSet->addObject($parent);

        $changeSet->publish();

        $this->assertSame('Subclass 1 changed', $this->getLive($parent)->Title);
        $this->assertSame([], UpdateChangeTypeExtension::$calls);
        $this->assertSame([], AfterPublishExtension::$calls);
    }

    public function testPublishRootDeletedInDraft(): void
    {
        $parent = $this->objFromFixture(ParentObject::class, 'parent1');
        $child = $this->objFromFixture(ChildObject::class, 'child1');
        $grandchild = $this->objFromFixture(GrandChildObject::class, 'grandchild1');
        $this->publish($parent);
        $parentID = $parent->ID;
        $childID = $child->ID;
        $grandchildID = $grandchild->ID;
        $liveParent = $this->getLive($parent);
        $this->assertInstanceOf(DataObject::class, $this->getLive($child));
        $this->assertInstanceOf(DataObject::class, $this->getLive($grandchild));

        $parent->delete();
        RecursivePublisher::singleton()->publish($liveParent);

        $this->assertNotInstanceOf(DataObject::class, $this->getLive($parent, $parentID));
        $this->assertNotInstanceOf(DataObject::class, $this->getLive($child, $childID));
        $this->assertNotInstanceOf(DataObject::class, $this->getLive($grandchild, $grandchildID));
    }

    public function testPublishRecordOwnedThroughTwoPaths(): void
    {
        $page = $this->objFromFixture(TestPage::class, 'page1_published');
        $page->Banners()->add($this->objFromFixture(Banner::class, 'banner2_published'));
        $image = $this->objFromFixture(Image::class, 'image1_published');
        $image->Title = 'Image 1 changed';
        $image->write();
        $this->publish($page);

        $imageCalls = [];
        foreach (UpdateChangeTypeExtension::$calls as $call) {
            if ($call['class'] === $image->baseClass() && $call['id'] === (int) $image->ID) {
                $imageCalls[] = $call;
            }
        }
        $this->assertCount(1, $imageCalls);
        $this->assertSame('Image 1 changed', $this->getLive($image)->Title);
    }

    public function testPublishNotInDB(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Items must be saved before they can be published');
        RecursivePublisher::singleton()->publish(new Subclass());
    }

    public function testPublishHookNoneToModified(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass2_published');
        $banner = $this->objFromFixture(RelatedMany::class, 'relatedmany4_published');
        $before = $this->getLiveVersions([$parent, $banner]);
        UpdateChangeTypeExtension::$callback = function (string $type) {
            return $type === RecursivePublisher::CHANGE_NONE ? RecursivePublisher::CHANGE_MODIFIED : $type;
        };

        $this->publish($parent);

        $after = $this->getLiveVersions([$parent, $banner]);
        $this->assertGreaterThan($before[0], $after[0]);
        $this->assertGreaterThan($before[1], $after[1]);
    }

    public function testPublishHookCreatedToNoneForOwned(): void
    {
        $parent = new Subclass();
        $parent->Title = 'New Parent';
        $parent->write();
        $banner = new RelatedMany();
        $banner->Title = 'New Banner';
        $banner->PageID = $parent->ID;
        $banner->write();
        UpdateChangeTypeExtension::$callback = function (string $type, string $class, int $id, bool $isRoot) {
            if (!$isRoot && $type === RecursivePublisher::CHANGE_CREATED) {
                return RecursivePublisher::CHANGE_NONE;
            }
            return $type;
        };

        $this->publish($parent);

        $this->assertSame('New Parent', $this->getLive($parent)->Title);
        $this->assertNotInstanceOf(DataObject::class, $this->getLive($banner));
    }

    public function testPublishHookArguments(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $banner = $this->objFromFixture(RelatedMany::class, 'relatedmany1_published');
        $parent->Title = 'Subclass 1 changed';
        $parent->write();

        $this->publish($parent);

        $parentCalls = $bannerCalls = [];
        foreach (UpdateChangeTypeExtension::$calls as $call) {
            if ($call['class'] === $parent->baseClass() && $call['id'] === (int) $parent->ID) {
                $parentCalls[] = $call;
            }
            if ($call['class'] === $banner->baseClass() && $call['id'] === (int) $banner->ID) {
                $bannerCalls[] = $call;
            }
        }
        $this->assertCount(1, $parentCalls);
        $this->assertTrue($parentCalls[0]['isRoot']);
        $this->assertSame(RecursivePublisher::CHANGE_MODIFIED, $parentCalls[0]['type']);
        $this->assertCount(1, $bannerCalls);
        $this->assertFalse($bannerCalls[0]['isRoot']);
        $this->assertSame(RecursivePublisher::CHANGE_NONE, $bannerCalls[0]['type']);
    }

    public function testPublishDoesNotRunChangeSetItemHook(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $parent->Title = 'Subclass 1 changed';
        $parent->write();

        $this->publish($parent);

        $this->assertSame(0, ChangeSetItemHookExtension::$calls);

        // Check the extension is applied, so the assertion above can fail
        $item = ChangeSetItem::create();
        $item->ObjectClass = $parent->baseClass();
        $item->ObjectID = $parent->ID;
        $item->getChangeType();
        $this->assertSame(1, ChangeSetItemHookExtension::$calls);
    }

    #[DataProvider('provideGetChangeTypeForVersions')]
    public function testGetChangeTypeForVersions(int $draft, int $live, string $expected): void
    {
        $this->assertSame($expected, RecursivePublisher::singleton()->getChangeTypeForVersions($draft, $live));
    }

    public static function provideGetChangeTypeForVersions(): array
    {
        return [
            'same version' => [2, 2, RecursivePublisher::CHANGE_NONE],
            'not on live' => [2, 0, RecursivePublisher::CHANGE_CREATED],
            'not on draft' => [0, 2, RecursivePublisher::CHANGE_DELETED],
            'different versions' => [3, 2, RecursivePublisher::CHANGE_MODIFIED],
        ];
    }

    public function testEnactChangeInvalidType(): void
    {
        $parent = $this->objFromFixture(Subclass::class, 'subclass1_published');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Invalid change type: invalid');
        RecursivePublisher::singleton()->enactChange($parent->baseClass(), $parent->ID, 'invalid');
    }

    private function publish(DataObject $record): void
    {
        $this->assertTrue($record->publishRecursive());
        $this->assertNoChangeSets();
    }

    private function assertNoChangeSets(): void
    {
        $this->assertSame(0, ChangeSet::get()->count());
        $this->assertSame(0, ChangeSetItem::get()->count());
    }

    /**
     * Get the record from the live stage, or null if it is not there. Use $id for deleted records.
     */
    private function getRecordKey(DataObject $record): string
    {
        return $record->baseClass() . '.' . $record->ID;
    }

    /**
     * @return array<string, string> Change types keyed by getRecordKey()
     */
    private function getHookChangeTypes(array $changes): array
    {
        $changeTypes = [];
        foreach ($changes as $change) {
            $changeTypes[$this->getRecordKey($change['record'])] = $change['changeType'];
        }
        return $changeTypes;
    }

    private function getLive(DataObject $record, ?int $id = null): ?DataObject
    {
        return Versioned::get_by_stage($record->baseClass(), Versioned::LIVE)->byID($id ?? $record->ID);
    }

    /**
     * @param DataObject[] $records
     * @return int[]
     */
    private function getLiveVersions(array $records): array
    {
        $versions = [];
        foreach ($records as $record) {
            $versions[] = (int) Versioned::get_versionnumber_by_stage(
                $record->baseClass(),
                Versioned::LIVE,
                $record->ID,
                false
            );
        }
        return $versions;
    }
}
