<?php

namespace SilverStripe\Versioned\Tests;

use DateTime;
use InvalidArgumentException;
use ReflectionMethod;
use DMS\PHPUnitExtensions\ArraySubset\ArraySubsetAsserts;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\Deprecation;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestSession;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectSchema;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\IdentityStore;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\RestoreAction;
use SilverStripe\Versioned\Tests\VersionedTest\TestGeneratedColumns;
use SilverStripe\Versioned\Versioned;

class VersionedTest extends SapphireTest
{
    protected static $fixture_file = 'VersionedTest.yml';

    public static $extra_dataobjects = [
        VersionedTest\TestObject::class,
        VersionedTest\Subclass::class,
        VersionedTest\AnotherSubclass::class,
        VersionedTest\RelatedWithoutversion::class,
        VersionedTest\SingleStage::class,
        VersionedTest\WithIndexes::class,
        VersionedTest\PublicStage::class,
        VersionedTest\PublicViaExtension::class,
        VersionedTest\CustomTable::class,
        VersionedTest\ChangeSetTestObject::class,
        VersionedTest\NoFixtureModel::class,
        VersionedTest\UnversionedWithField::class,
        VersionedTest\UnversionedWithField::class,
        VersionedTest\TestGeneratedColumns::class,
    ];

    public function testUniqueIndexes()
    {
        $tableExpectations = [
            'VersionedTest_WithIndexes' =>
                ['value' => true, 'message' => 'Unique indexes are unique in main table'],
            'VersionedTest_WithIndexes_Versions' =>
                ['value' => false, 'message' => 'Unique indexes are no longer unique in _Versions table'],
            'VersionedTest_WithIndexes_Live' =>
                ['value' => true, 'message' => 'Unique indexes are unique in _Live table'],
        ];

        // Test each table's performance
        foreach ($tableExpectations as $tableName => $expectation) {
            $indexes = DB::get_schema()->indexList($tableName);

            // Check for presence of all unique indexes
            $indexColumns = [];
            foreach ($indexes as $index) {
                $indexColumns = array_merge($indexColumns, $index['columns']);
            }
            $expectedColumns = ['UniqA ASC', 'UniqS ASC'];
            foreach ($expectedColumns as $column) {
                $this->assertContains($column, $indexColumns);
            }

            // Check unique -> non-unique conversion
            foreach ($indexes as $indexKey => $indexSpec) {
                if (array_intersect($indexSpec['columns'] ?? [], $expectedColumns)) {
                    $isUnique = $indexSpec['type'] === 'unique';
                    $this->assertEquals($isUnique, $expectation['value'], $expectation['message']);
                }
            }
        }
    }

    public function testDeletingOrphanedVersions()
    {
        $obj = new VersionedTest\Subclass();
        $obj->ExtraField = 'Foo'; // ensure that child version table gets written
        $obj->write();
        $obj->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);

        $obj->ExtraField = 'Bar'; // ensure that child version table gets written
        $obj->write();
        $obj->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);

        $versions = DB::query(
            "SELECT COUNT(*) FROM \"VersionedTest_Subclass_Versions\""
            . " WHERE \"RecordID\" = '$obj->ID'"
        )->value();

        $this->assertGreaterThan(0, $versions, 'At least 1 version exists in the history of the page');

        // Force orphaning of all versions created earlier, only on parent record.
        // The child versiones table should still have the correct relationship
        DB::query("DELETE FROM \"VersionedTest_DataObject_Versions\" WHERE \"RecordID\" = $obj->ID");

        // insert a record with no primary key (ID)
        DB::query("INSERT INTO \"VersionedTest_DataObject_Versions\" (\"RecordID\") VALUES ($obj->ID)");

        // expose cleanupVersionedOrphans and invoke
        // Note: Pass in table names in incorrect case intentionally
        // to test that it internally corrects itself
        $method = new ReflectionMethod(Versioned::class, 'cleanupVersionedOrphans');
        $extension = $obj->getExtensionInstance(Versioned::class);
        $extension->setOwner($obj);
        try {
            $method->invoke($extension, 'VersionedTest_Dataobject_versions', 'versionedTest_subclass_versions');
        } finally {
            $extension->clearOwner();
        }

        // Check orphaned records remaining
        $versions = DB::query(
            "SELECT COUNT(*) FROM \"VersionedTest_Subclass_Versions\""
            . " WHERE \"RecordID\" = '$obj->ID'"
        )->value();
        $this->assertEquals(0, $versions, 'Orphaned versions on child tables are removed');

        // test that it doesn't delete records that we need
        $obj->write();
        $obj->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);

        $count = DB::query(
            "SELECT COUNT(*) FROM \"VersionedTest_Subclass_Versions\""
            . " WHERE \"RecordID\" = '$obj->ID'"
        )->value();

        $extension->setOwner($obj);
        try {
            $method->invoke($extension, 'VersionedTest_Dataobject_versions', 'VersionedTest_Subclass_Versions');
        } finally {
            $extension->clearOwner();
        }

        $count2 = DB::query(
            "SELECT COUNT(*) FROM \"VersionedTest_Subclass_Versions\""
            . " WHERE \"RecordID\" = '$obj->ID'"
        )->value();

        $this->assertEquals($count, $count2);
    }

    public function testCustomTable()
    {
        $obj = new VersionedTest\CustomTable();
        $obj->Title = 'my object';
        $obj->write();
        $id = $obj->ID;
        $obj->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $obj->Title = 'new title';
        $obj->write();

        $liveRecord = Versioned::get_by_stage(VersionedTest\CustomTable::class, Versioned::LIVE)->byID($id);
        $draftRecord = Versioned::get_by_stage(VersionedTest\CustomTable::class, Versioned::DRAFT)->byID($id);

        $this->assertEquals('my object', $liveRecord->Title);
        $this->assertEquals('new title', $draftRecord->Title);
    }

    /**
     * Test that publishing from invalid stage will throw exception
     */
    public function testInvalidPublish()
    {
        $obj = new VersionedTest\Subclass();
        $obj->ExtraField = 'Foo'; // ensure that child version table gets written
        $obj->write();
        $class = VersionedTest\TestObject::class;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Can't find {$class}#{$obj->ID} in stage Live");

        // Fail publishing from live to stage
        $obj->copyVersionToStage(Versioned::LIVE, Versioned::DRAFT);
    }

    public function testDuplicate()
    {
        $obj1 = new VersionedTest\Subclass();
        $obj1->ExtraField = 'Foo';
        $obj1->write(); // version 1
        $obj1->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE); // version 2
        $obj1->ExtraField = 'Foo2';
        $obj1->write(); // version 3

        // Make duplicate
        $obj2 = $obj1->duplicate();

        // Check records differ
        $this->assertNotEquals($obj1->ID, $obj2->ID);
        $this->assertEquals(3, $obj1->Version);
        $this->assertEquals(1, $obj2->Version);
    }

    public function testForceChangeUpdatesVersion()
    {
        $obj = new VersionedTest\TestObject();
        $obj->Name = "test";
        $obj->write();

        $oldVersion = $obj->Version;
        $obj->forceChange();
        $obj->write();

        $this->assertTrue(
            ($obj->Version > $oldVersion),
            "A object Version is increased when just calling forceChange() without any other changes"
        );
    }

    /**
     * Test Versioned::get_including_deleted()
     * This test seems to be testing edge cases and some rippling effects.
     * See testGetIncludingDeleted for a pure test of results from get_including_deleted()
     */
    public function testGetIncludingDeletedWithOtherStuff()
    {
        // Get all ids of pages
        $allPageIDs = DataObject::get(VersionedTest\TestObject::class)
            ->where("\"ParentID\" = 0")
            ->orderBy("\"VersionedTest_DataObject\".\"ID\" ASC")->column('ID');

        // Modify a page, ensuring that the Version ID and Record ID will differ,
        // and then subsequently delete it
        /** @var VersionedTest\TestObject $targetPage */
        $targetPage = $this->objFromFixture(VersionedTest\TestObject::class, 'page3');
        $targetPage->Content = 'To be deleted';
        $targetPage->write();
        $targetPage->delete();

        // Get all items, ignoring deleted
        $remainingPages = DataObject::get(VersionedTest\TestObject::class)
            ->where("\"ParentID\" = 0")
            ->orderBy("\"VersionedTest_DataObject\".\"ID\" ASC");
        // Check that page 3 has gone
        $this->assertNotNull($remainingPages);
        $this->assertEquals(["Page 1", "Page 2", "Subclass Page 1"], $remainingPages->column('Title'));

        // Get all including deleted
        $allPages = Versioned::get_including_deleted(
            VersionedTest\TestObject::class,
            "\"ParentID\" = 0",
            "\"VersionedTest_DataObject\".\"ID\" ASC"
        );
        // Check that page 3 is still there
        $this->assertEquals(["Page 1", "Page 2", "Page 3", "Subclass Page 1"], $allPages->column('Title'));

        // Check that the returned pages have the correct IDs
        $this->assertEquals($allPageIDs, $allPages->column('ID'));

        // Check that this still works if we switch to reading the other stage
        Versioned::set_stage(Versioned::LIVE);
        $allPages = Versioned::get_including_deleted(
            VersionedTest\TestObject::class,
            "\"ParentID\" = 0",
            "\"VersionedTest_DataObject\".\"ID\" ASC"
        );
        $this->assertEquals(["Page 1", "Page 2", "Page 3", "Subclass Page 1"], $allPages->column('Title'));

        // Check that the returned pages still have the correct IDs
        $this->assertEquals($allPageIDs, $allPages->column('ID'));
    }

    public function testVersionedFieldsAdded()
    {
        $obj = new VersionedTest\TestObject();
        // Check that the Version column is added as a full-fledged column
        $this->assertInstanceOf('SilverStripe\\ORM\\FieldType\\DBInt', $obj->dbObject('Version'));

        $obj2 = new VersionedTest\Subclass();
        // Check that the Version column is added as a full-fledged column
        $this->assertInstanceOf('SilverStripe\\ORM\\FieldType\\DBInt', $obj2->dbObject('Version'));
    }

    public function testVersionedFieldsNotInCMS()
    {
        $obj = new VersionedTest\TestObject();

        // the version field in cms causes issues with Versioned::augmentWrite()
        $this->assertNull($obj->getCMSFields()->dataFieldByName('Version'));
    }

    public function testPublishCreateNewVersion()
    {
        /** @var VersionedTest\TestObject $page1 */
        $page1 = $this->objFromFixture(VersionedTest\TestObject::class, 'page1');
        $page1->Content = 'orig';
        $page1->write();
        $firstVersion = $page1->Version;
        $page1->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertEquals(
            $firstVersion,
            $page1->Version,
            'publish() with $createNewVersion=FALSE does not create a new version'
        );

        $page1->Content = 'changed';
        $page1->write();
        $secondVersion = $page1->Version;
        $this->assertTrue($firstVersion < $secondVersion, 'write creates new version');

        $page1->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        /** @var VersionedTest\TestObject $thirdVersionObject */
        $thirdVersionObject = Versioned::get_latest_version(VersionedTest\TestObject::class, $page1->ID);
        $thirdVersion = $thirdVersionObject->Version;
        $liveVersion = Versioned::get_versionnumber_by_stage(VersionedTest\TestObject::class, 'Live', $page1->ID);
        $stageVersion = Versioned::get_versionnumber_by_stage(VersionedTest\TestObject::class, 'Stage', $page1->ID);
        $this->assertTrue(
            $secondVersion < $thirdVersion,
            'publish() with $createNewVersion=TRUE creates a new version'
        );
        $this->assertEquals(
            $liveVersion,
            $thirdVersion,
            'publish() with $createNewVersion=TRUE publishes to live'
        );
        $this->assertEquals(
            $stageVersion,
            $thirdVersion,
            'publish() with $createNewVersion=TRUE also updates draft'
        );
    }

    public function testRollbackSingle()
    {
        /** @var VersionedTest\AnotherSubclass $page1 */
        $page1 = $this->objFromFixture(VersionedTest\AnotherSubclass::class, 'subclass1');
        $page1->Content = 'orig';
        $page1->write();
        $page1->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $origVersion = $page1->Version;

        // New version
        $page1->Content = 'changed';
        $page1->write();
        $page1->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $changedVersion = $page1->Version;

        // Third version
        $page1->Content = 'should be discarded';
        $page1->rollbackSingle($origVersion);
        $page1 = Versioned::get_by_stage(VersionedTest\TestObject::class, Versioned::DRAFT)
            ->byID($page1->ID);
        /** @var VersionedTest\AnotherSubclass $page1Live */
        $page1Live = Versioned::get_by_stage(VersionedTest\TestObject::class, Versioned::LIVE)
            ->byID($page1->ID);

        $this->assertGreaterThan($changedVersion, $page1->Version, 'Create a new higher version number');
        $this->assertEquals('orig', $page1->Content, 'Copies the content from the old version');
        $this->assertEquals('changed', $page1Live->Content);
    }

    public function testDeleteFromStage()
    {
        /** @var VersionedTest\TestObject $page1 */
        $page1 = $this->objFromFixture(VersionedTest\TestObject::class, 'page1');
        $pageID = $page1->ID;

        $page1->Content = 'orig';
        $page1->write();
        $page1->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);

        $this->assertEquals(
            1,
            DB::query('SELECT COUNT(*) FROM "VersionedTest_DataObject" WHERE "ID" = '.$pageID)->value()
        );
        $this->assertEquals(
            1,
            DB::query('SELECT COUNT(*) FROM "VersionedTest_DataObject_Live" WHERE "ID" = '.$pageID)->value()
        );

        $page1->deleteFromStage('Live');

        // Confirm that deleteFromStage() doesn't manipulate the original record
        $this->assertEquals($pageID, $page1->ID);

        $this->assertEquals(
            1,
            DB::query('SELECT COUNT(*) FROM "VersionedTest_DataObject" WHERE "ID" = '.$pageID)->value()
        );
        $this->assertEquals(
            0,
            DB::query('SELECT COUNT(*) FROM "VersionedTest_DataObject_Live" WHERE "ID" = '.$pageID)->value()
        );

        $page1->delete();

        $this->assertEquals(0, $page1->ID);
        $this->assertEquals(
            0,
            DB::query('SELECT COUNT(*) FROM "VersionedTest_DataObject" WHERE "ID" = '.$pageID)->value()
        );
        $this->assertEquals(
            0,
            DB::query('SELECT COUNT(*) FROM "VersionedTest_DataObject_Live" WHERE "ID" = '.$pageID)->value()
        );
    }

    public function testDeleteFromChangeSets()
    {
        /** @var VersionedTest\ChangeSetTestObject $page1 */
        $page1 = $this->objFromFixture(VersionedTest\ChangeSetTestObject::class, 'page1');
        /** @var VersionedTest\ChangeSetTestObject $page2 */
        $page2 = $this->objFromFixture(VersionedTest\ChangeSetTestObject::class, 'page2');
        /** @var VersionedTest\ChangeSetTestObject $page2a */
        $page2a = $this->objFromFixture(VersionedTest\ChangeSetTestObject::class, 'page2a');
        /** @var VersionedTest\ChangeSetTestObject $page3 */
        $page3 = $this->objFromFixture(VersionedTest\ChangeSetTestObject::class, 'page3');

        // "cs1" will contain 4 items (1 and 2 explicit, 2a and 2b implicit)
        $cs1 = new ChangeSet();
        $cs1->write();
        $cs1->addObject($page1);
        $cs1->addObject($page2);
        $this->assertEquals(
            [
                'Page 1',
                'Page 2',
                'Page 2a',
                'Page 2b',
            ],
            ArrayList::create($cs1->Changes()->toArray())
                ->sort('Title')
                ->column('Title')
        );

        // "cs2" adds 2, 2a, and 3, but will include 2a explicitly
        $cs2 = new ChangeSet();
        $cs2->write();
        $cs2->addObject($page2);
        $cs2->addObject($page2a);
        $cs2->addObject($page3);
        $this->assertEquals(
            [
                'Page 2',
                'Page 2a',
                'Page 2b',
                'Page 3'
            ],
            ArrayList::create($cs2->Changes()->toArray())
                ->sort('Title')
                ->column('Title')
        );

        // "cs1" will now contain 3 item, but "cs2" is unchanged
        Deprecation::withSuppressedNotice(fn() => $page1->deleteFromChangeSets());
        $this->assertEquals(
            [
                'Page 2',
                'Page 2a',
                'Page 2b',
            ],
            ArrayList::create($cs1->Changes()->toArray())
                ->sort('Title')
                ->column('Title')
        );

        // Will remove all remaining changes from cs1
        Deprecation::withSuppressedNotice(fn() => $page2->deleteFromChangeSets());
        $this->assertEquals(0, $cs1->Changes()->count());

        // 2a was added explicitly, so isn't automatically removed from cs2
        $this->assertEquals(
            [
                'Page 2a',
                'Page 3'
            ],
            ArrayList::create($cs2->Changes()->toArray())
                ->sort('Title')
                ->column('Title')
        );
    }

    public function testWritingNewToStage()
    {
        $origReadingMode = Versioned::get_reading_mode();

        Versioned::set_stage(Versioned::DRAFT);
        $page = new VersionedTest\TestObject();
        $page->Title = "testWritingNewToStage";
        $page->write();

        $live = Versioned::get_by_stage(
            VersionedTest\TestObject::class,
            'Live',
            [
            '"VersionedTest_DataObject_Live"."ID"' => $page->ID
            ]
        );
        $this->assertEquals(0, $live->count());

        $stage = Versioned::get_by_stage(
            VersionedTest\TestObject::class,
            'Stage',
            [
            '"VersionedTest_DataObject"."ID"' => $page->ID
            ]
        );
        $this->assertEquals(1, $stage->count());
        $this->assertEquals($stage->First()->Title, 'testWritingNewToStage');

        Versioned::set_reading_mode($origReadingMode);
    }

    /**
     * Writing a page to live should update both draft and live tables
     */
    public function testWritingNewToLive()
    {
        Versioned::set_stage(Versioned::LIVE);
        $page = new VersionedTest\TestObject();
        $page->Title = "testWritingNewToLive";
        $page->write();

        $live = Versioned::get_by_stage(
            VersionedTest\TestObject::class,
            'Live',
            [
            '"VersionedTest_DataObject_Live"."ID"' => $page->ID
            ]
        );
        $this->assertEquals(1, $live->count());
        /** @var Versioned|DataObject $liveRecord */
        $liveRecord = $live->First();
        $this->assertEquals($liveRecord->Title, 'testWritingNewToLive');

        $stage = Versioned::get_by_stage(
            VersionedTest\TestObject::class,
            'Stage',
            [
            '"VersionedTest_DataObject"."ID"' => $page->ID
            ]
        );
        $this->assertEquals(1, $stage->count());
        /** @var Versioned|DataObject $stageRecord */
        $stageRecord = $stage->first();
        $this->assertEquals($stageRecord->Title, 'testWritingNewToLive');

        // Both records have the same version
        $this->assertEquals($liveRecord->Version, $stageRecord->Version);
    }

    /**
     * Tests DataObject::hasOwnTableDatabaseField
     */
    public function testHasOwnTableDatabaseFieldWithVersioned()
    {
        $schema = DataObject::getSchema();

        $this->assertNull(
            $schema->fieldSpec(DataObject::class, 'Version', DataObjectSchema::UNINHERITED),
            'Plain models have no version field.'
        );
        $this->assertEquals(
            'Int',
            $schema->fieldSpec(VersionedTest\TestObject::class, 'Version', DataObjectSchema::UNINHERITED),
            'The versioned ext adds an Int version field.'
        );
        $this->assertNull(
            $schema->fieldSpec(VersionedTest\Subclass::class, 'Version', DataObjectSchema::UNINHERITED),
            'Sub-classes of a versioned model don\'t have a Version field.'
        );
        $this->assertNull(
            $schema->fieldSpec(VersionedTest\AnotherSubclass::class, 'Version', DataObjectSchema::UNINHERITED),
            'Sub-classes of a versioned model don\'t have a Version field.'
        );
        $this->assertEquals(
            'Varchar(255)',
            $schema->fieldSpec(VersionedTest\UnversionedWithField::class, 'Version', DataObjectSchema::UNINHERITED),
            'Models w/o Versioned can have their own Version field.'
        );
    }

    /**
     * Test that SQLSelect::queriedTables() applies the version-suffixes properly.
     */
    public function testQueriedTables()
    {
        Versioned::set_stage(Versioned::LIVE);

        $this->assertEquals(
            [
            'VersionedTest_DataObject_Live',
            'VersionedTest_Subclass_Live',
            ],
            DataObject::get(VersionedTest\Subclass::class)->dataQuery()->query()->queriedTables()
        );
    }

    /**
     * Virtual "sleep" that doesn't actually slow execution, only advances DBDateTime::now()
     *
     * @param int $minutes
     */
    protected function sleep($minutes)
    {
        $now = DBDatetime::now();
        $date = DateTime::createFromFormat('Y-m-d H:i:s', $now->getValue());
        $date->modify("+{$minutes} minutes");
        DBDatetime::set_mock_now($date->format('Y-m-d H:i:s'));
    }

    /**
     * Tests records selected by specific version
     */
    public function testGetVersion()
    {
        // Create a few initial versions to ensure this version
        // doesn't clash with child versions
        $this->sleep(1);
        /** @var VersionedTest\TestObject $page2 */
        $page2 = $this->objFromFixture(VersionedTest\TestObject::class, 'page2');
        $page2->Title = 'dummy1';
        $page2->write();
        $this->sleep(1);
        $page2->Title = 'dummy2';
        $page2->write();
        $this->sleep(1);
        $page2->Title = 'Page 2 - v1';
        $page2->write();
        $version1Date = $page2->LastEdited;
        $version1 = $page2->Version;

        // Create another version where this object and some
        // child records have been modified
        $this->sleep(1);
        /** @var VersionedTest\TestObject $page2a */
        $page2a = $this->objFromFixture(VersionedTest\TestObject::class, 'page2a');
        $page2a->Title = 'Page 2a - v2';
        $page2a->write();
        $this->sleep(1);
        $page2->Title = 'Page 2 - v2';
        $page2->write();
        $version2Date = $page2->LastEdited;
        $version2 = $page2->Version;
        $this->assertGreaterThan($version1, $version2);
        $this->assertListEquals(
            [
                ['Title' => 'Page 2a - v2'],
                ['Title' => 'Page 2b'],
            ],
            $page2->Children()
        );

        // test selecting v1
        /** @var VersionedTest\TestObject $page2v1 */
        $page2v1 = Versioned::get_version(VersionedTest\TestObject::class, $page2->ID, $version1);
        $this->assertEquals('Page 2 - v1', $page2v1->Title);

        // When selecting v1, related records should by filtered by
        // the modified date of that version
        $archiveParms = [
            'Versioned.mode' => 'archive',
            'Versioned.date' => $version1Date,
            'Versioned.stage' => Versioned::DRAFT,
        ];
        $this->assertEquals($archiveParms, $page2v1->getInheritableQueryParams());
        $queryParms = $page2v1->Children()->getQueryParams();
        foreach ($queryParms as $key => $val) {
            if (!array_key_exists($key, $archiveParms ?? [])) {
                continue;
            }
            $this->assertSame($val, $queryParms[$key], "queryParms[$key] should be $val");
        }
        $this->assertListEquals(
            [
                ['Title' => 'Page 2a'],
                ['Title' => 'Page 2b'],
            ],
            $page2v1->Children()
        );

        // When selecting v2, we get the same as on stage
        /** @var VersionedTest\TestObject $page2v2 */
        $page2v2 = Versioned::get_version(VersionedTest\TestObject::class, $page2->ID, $version2);
        $this->assertEquals('Page 2 - v2', $page2v2->Title);

        // When selecting v2, related records should by filtered by
        // the modified date of that version
        $archiveParms = [
            'Versioned.mode' => 'archive',
            'Versioned.date' => $version2Date,
            'Versioned.stage' => Versioned::DRAFT,
        ];
        $this->assertEquals($archiveParms, $page2v2->getInheritableQueryParams());
        $queryParms = $page2v1->Children()->getQueryParams();
        foreach ($queryParms as $key => $val) {
            if (!array_key_exists($key, $archiveParms ?? [])) {
                continue;
            }
            $this->assertSame($val, $queryParms[$key], "queryParms[$key] should be $val");
        }
        $this->assertListEquals(
            [
                ['Title' => 'Page 2a - v2'],
                ['Title' => 'Page 2b'],
            ],
            $page2v2->Children()
        );
    }

    public function testGetVersionWhenClassnameChanged()
    {
        $obj = new VersionedTest\TestObject;
        $obj->Name = "test";
        $obj->write();
        $obj->Name = "test2";
        $obj->ClassName = VersionedTest\Subclass::class;
        $obj->write();
        $subclassVersion = $obj->Version;

        $obj->Name = "test3";
        $obj->ClassName = VersionedTest\TestObject::class;
        $obj->write();

        // We should be able to pass the subclass and still get the correct class back
        /** @var VersionedTest\Subclass $obj2 */
        $obj2 = Versioned::get_version(VersionedTest\Subclass::class, $obj->ID, $subclassVersion);
        $this->assertInstanceOf(VersionedTest\Subclass::class, $obj2);
        $this->assertEquals("test2", $obj2->Name);

        /** @var VersionedTest\Subclass $obj3 */
        $obj3 = Versioned::get_latest_version(VersionedTest\Subclass::class, $obj->ID);
        $this->assertEquals("test3", $obj3->Name);
        $this->assertInstanceOf(VersionedTest\TestObject::class, $obj3);
    }

    public function testArchiveVersion()
    {
        // In 2005 this file was created
        DBDatetime::set_mock_now('2005-01-01 00:00:00');
        $testPage = new VersionedTest\Subclass();
        $testPage->Title = 'Archived page';
        $testPage->Content = 'This is the content from 2005';
        $testPage->ExtraField = '2005';
        $testPage->write();

        // In 2007 we updated it
        DBDatetime::set_mock_now('2007-01-01 00:00:00');
        $testPage->Content = "It's 2007 already!";
        $testPage->ExtraField = '2007';
        $testPage->write();

        // In 2009 we updated it again
        DBDatetime::set_mock_now('2009-01-01 00:00:00');
        $testPage->Content = "I'm enjoying 2009";
        $testPage->ExtraField = '2009';
        $testPage->write();

        // End mock, back to the present day:)
        DBDatetime::clear_mock_now();

        // Test 1 - 2006 Content
        singleton(VersionedTest\Subclass::class)->flushCache(true);
        Versioned::set_reading_mode('Archive.2006-01-01 00:00:00');
        /** @var VersionedTest\Subclass $testPage2006 */
        $testPage2006 = DataObject::get(VersionedTest\Subclass::class)->filter(['Title' => 'Archived page'])->first();
        $this->assertInstanceOf(VersionedTest\Subclass::class, $testPage2006);
        $this->assertEquals("2005", $testPage2006->ExtraField);
        $this->assertEquals("This is the content from 2005", $testPage2006->Content);

        // Test 2 - 2008 Content
        singleton(VersionedTest\Subclass::class)->flushCache(true);
        Versioned::set_reading_mode('Archive.2008-01-01 00:00:00');
        /** @var VersionedTest\Subclass $testPage2008 */
        $testPage2008 = DataObject::get(VersionedTest\Subclass::class)->filter(['Title' => 'Archived page'])->first();
        $this->assertInstanceOf(VersionedTest\Subclass::class, $testPage2008);
        $this->assertEquals("2007", $testPage2008->ExtraField);
        $this->assertEquals("It's 2007 already!", $testPage2008->Content);

        // Test 3 - Today
        singleton(VersionedTest\Subclass::class)->flushCache(true);
        Versioned::set_reading_mode('Stage.Stage');
        /** @var VersionedTest\Subclass $testPageCurrent */
        $testPageCurrent = DataObject::get(VersionedTest\Subclass::class)->filter(['Title' => 'Archived page'])
            ->first();
        $this->assertInstanceOf(VersionedTest\Subclass::class, $testPageCurrent);
        $this->assertEquals("2009", $testPageCurrent->ExtraField);
        $this->assertEquals("I'm enjoying 2009", $testPageCurrent->Content);
    }

    /**
     * Test that archive works on live stage
     */
    public function testArchiveLive()
    {
        Versioned::set_stage(Versioned::LIVE);
        $this->logInWithPermission('ADMIN');
        $record = new VersionedTest\TestObject();
        $record->Name = 'test object';
        // Writing in live mode should write to draft as well
        $record->write();
        $recordID = $record->ID;
        $this->assertTrue($record->isPublished());
        $this->assertTrue($record->isOnDraft());

        // Delete in live
        /** @var VersionedTest\TestObject $recordLive */
        $recordLive = VersionedTest\TestObject::get()->byID($recordID);
        $recordLive->doArchive();
        $this->assertFalse($recordLive->isPublished());
        $this->assertFalse($recordLive->isOnDraft());
    }

    /**
     * Test archive works on draft
     */
    public function testArchiveDraft()
    {
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');
        $record = new VersionedTest\TestObject();
        $record->Name = 'test object';

        // Writing in draft mode requires publishing to effect on live
        $record->write();
        $record->publishRecursive();
        $recordID = $record->ID;
        $this->assertTrue($record->isPublished());
        $this->assertTrue($record->isOnDraft());

        // Delete in draft
        /** @var VersionedTest\TestObject $recordDraft */
        $recordDraft = VersionedTest\TestObject::get()->byID($recordID);
        $recordDraft->doArchive();
        $this->assertFalse($recordDraft->isPublished());
        $this->assertFalse($recordDraft->isOnDraft());
    }

    public function testAllVersions()
    {
        // In 2005 this file was created
        DBDatetime::set_mock_now('2005-01-01 00:00:00');
        $testPage = new VersionedTest\Subclass();
        $testPage->Title = 'Archived page';
        $testPage->Content = 'This is the content from 2005';
        $testPage->ExtraField = '2005';
        $testPage->write();

        // In 2007 we updated it
        DBDatetime::set_mock_now('2007-01-01 00:00:00');
        $testPage->Content = "It's 2007 already!";
        $testPage->ExtraField = '2007';
        $testPage->write();

        // Check both versions are returned
        $versions = Versioned::get_all_versions(VersionedTest\Subclass::class, $testPage->ID);
        $content = [];
        $extraFields = [];
        foreach ($versions as $version) {
            $content[] = $version->Content;
            $extraFields[] = $version->ExtraField;
        }

        $this->assertEquals($versions->Count(), 2, 'All versions returned');
        $this->assertEquals(
            $content,
            ['This is the content from 2005', "It's 2007 already!"],
            'Version fields returned'
        );
        $this->assertEquals($extraFields, ['2005', '2007'], 'Version fields returned');

        // In 2009 we updated it again
        DBDatetime::set_mock_now('2009-01-01 00:00:00');
        $testPage->Content = "I'm enjoying 2009";
        $testPage->ExtraField = '2009';
        $testPage->write();

        // End mock, back to the present day:)
        DBDatetime::clear_mock_now();

        $versions = Versioned::get_all_versions(VersionedTest\Subclass::class, $testPage->ID);
        $content = [];
        $extraFields = [];
        foreach ($versions as $version) {
            $content[] = $version->Content;
            $extraFields[] = $version->ExtraField;
        }

        $this->assertEquals($versions->Count(), 3, 'Additional all versions returned');
        $this->assertEquals(
            $content,
            ['This is the content from 2005', "It's 2007 already!", "I'm enjoying 2009"],
            'Additional version fields returned'
        );
        $this->assertEquals($extraFields, ['2005', '2007', '2009'], 'Additional version fields returned');
    }

    public function testAllVersionsOnUnsavedRecord()
    {
        $newPage = new VersionedTest\Subclass();
        $this->assertCount(0, $newPage->Versions(), 'No versions on unsaved record');

        $singleton = VersionedTest\Subclass::singleton();
        $this->assertCount(0, $singleton->Versions(), 'No versions for singleton');
    }

    public function testArchiveRelatedDataWithoutVersioned()
    {
        DBDatetime::set_mock_now('2009-01-01 00:00:00');

        $relatedData = new VersionedTest\RelatedWithoutversion();
        $relatedData->Name = 'Related Data';
        $relatedDataId = $relatedData->write();

        $testData = new VersionedTest\TestObject();
        $testData->Title = 'Test';
        $testData->Content = 'Before Content';
        $testData->Related()->add($relatedData);
        $id = $testData->write();

        DBDatetime::set_mock_now('2010-01-01 00:00:00');
        $testData->Content = 'After Content';
        $testData->write();

        Versioned::reading_archived_date('2009-01-01 19:00:00');

        /** @var VersionedTest\TestObject $fetchedData */
        $fetchedData = VersionedTest\TestObject::get()->byId($id);
        $this->assertEquals('Before Content', $fetchedData->Content, 'We see the correct content of the older version');

        /** @var VersionedTest\RelatedWithoutversion $relatedData */
        $relatedData = VersionedTest\RelatedWithoutversion::get()->byId($relatedDataId);
        $this->assertEquals(
            1,
            $relatedData->Related()->count(),
            'We have a relation, with no version table, querying it still works'
        );
    }

    public function testVersionedWithSingleStage()
    {
        $tables = DB::table_list();
        $this->assertContains(
            'versionedtest_singlestage',
            array_keys($tables ?? []),
            'Contains base table'
        );

        $this->assertContains(
            'versionedtest_singlestage_versions',
            array_keys($tables ?? []),
            'Contains versions table'
        );
        $this->assertNotContains(
            'versionedtest_singlestage_live',
            array_keys($tables ?? []),
            'Does not contain separate table with _Live suffix'
        );
        $this->assertNotContains(
            'versionedtest_singlestage_stage',
            array_keys($tables ?? []),
            'Does not contain separate table with _Stage suffix'
        );

        Versioned::set_stage(Versioned::DRAFT);
        $obj = new VersionedTest\SingleStage(['Name' => 'MyObj']);
        $obj->write();
        $this->assertNotNull(
            VersionedTest\SingleStage::get()->byID($obj->ID),
            'Writes to and reads from default stage if its set explicitly'
        );

        Versioned::set_stage(Versioned::LIVE);
        $obj = new VersionedTest\SingleStage(['Name' => 'MyObj']);
        $obj->write();
        $this->assertNotNull(
            VersionedTest\SingleStage::get()->byID($obj->ID),
            'Writes to and reads from default stage even if a non-matching stage is set'
        );
    }

    public function testSingleStageDraftPublished()
    {

        $obj = new VersionedTest\SingleStage(['Name' => 'MyObj']);
        $this->assertFalse($obj->isOnDraft());
        $this->assertFalse($obj->isPublished());

        $obj->write();
        $this->assertTrue($obj->isOnDraft());
        $this->assertTrue($obj->isPublished());

        $id = $obj->ID;
        $obj->delete();
        $this->assertFalse($obj->isOnDraft());
        $this->assertFalse($obj->isPublished());

        $recoveredObj = Versioned::get_latest_version(VersionedTest\SingleStage::class, $id);
        $this->assertFalse($recoveredObj->isOnDraft());
        $this->assertFalse($recoveredObj->isPublished());
    }

    /**
     * Test that publishing processes respects lazy loaded fields
     */
    public function testLazyLoadFields()
    {
        $originalMode = Versioned::get_reading_mode();

        // Generate staging record and retrieve it from stage in live mode
        Versioned::set_stage(Versioned::DRAFT);
        $obj = new VersionedTest\Subclass();
        $obj->Name = 'bob';
        $obj->ExtraField = 'Field Value';
        $obj->write();
        $objID = $obj->ID;
        $filter = sprintf('"VersionedTest_DataObject"."ID" = \'%d\'', Convert::raw2sql($objID));
        Versioned::set_stage(Versioned::LIVE);

        // Check fields are unloaded prior to access
        /** @var VersionedTest\TestObject $objLazy */
        $objLazy = Versioned::get_one_by_stage(VersionedTest\TestObject::class, 'Stage', $filter, false);
        $lazyFields = $objLazy->getQueriedDatabaseFields();
        $this->assertTrue(isset($lazyFields['ExtraField_Lazy']));
        $this->assertEquals(VersionedTest\Subclass::class, $lazyFields['ExtraField_Lazy']);

        // Check lazy loading works when viewing a Stage object in Live mode
        $this->assertEquals('Field Value', $objLazy->ExtraField);

        // Test that writeToStage respects lazy loaded fields
        $objLazy = Versioned::get_one_by_stage(VersionedTest\TestObject::class, 'Stage', $filter, false);
        $objLazy->writeToStage('Live');
        $objLive = Versioned::get_one_by_stage(VersionedTest\TestObject::class, 'Live', $filter, false);
        $liveLazyFields = $objLive->getQueriedDatabaseFields();

        // Check fields are unloaded prior to access
        $this->assertTrue(isset($liveLazyFields['ExtraField_Lazy']));
        $this->assertEquals(VersionedTest\Subclass::class, $liveLazyFields['ExtraField_Lazy']);

        // Check that live record has original value
        $this->assertEquals('Field Value', $objLive->ExtraField);

        Versioned::set_reading_mode($originalMode);
    }

    public function testLazyLoadFieldsRetrieval()
    {
        // Set reading mode to Stage
        Versioned::set_stage(Versioned::DRAFT);

        // Create object only in reading stage
        $original = new VersionedTest\Subclass();
        $original->ExtraField = 'Foo';
        $original->write();

        // Query for object using base class
        $query = VersionedTest\TestObject::get()->filter('ID', $original->ID);

        // Set reading mode to Live
        Versioned::set_stage(Versioned::LIVE);

        $fetched = $query->first();
        $this->assertTrue($fetched instanceof VersionedTest\Subclass);
        $this->assertEquals($original->ID, $fetched->ID); // Eager loaded
        $this->assertEquals($original->ExtraField, $fetched->ExtraField); // Lazy loaded
    }

    public function testReadingNotPersistentWhenUseSessionFalse()
    {
        Config::modify()->set(Versioned::class, 'use_session', false);

        $session = new Session([]);
        $this->logInWithPermission('ADMIN');

        Director::test('/?stage=Stage', null, $session);
        $this->assertNull(
            $session->get('readingMode'),
            'Check querystring does not change reading mode'
        );

        Director::test('/', null, $session);
        $this->assertNull(
            $session->get('readingMode'),
            'Check that subsequent requests in the same session do not have a changed reading mode'
        );
    }

    /**
     * Used to keep the default Controller for subsequent tests after testReadingPersistentWhenUseSessionTrue()
     * because that uses TestSession which will remove all Controllers on TestSession::_destruct()
     *
     * @var Controller
     */
    protected static $defaultController;

    protected function setUp(): void
    {
        $controller = Controller::curr();
        if (!static::$defaultController && $controller) {
            static::$defaultController = $controller;
        }
        if (!$controller && static::$defaultController) {
            static::$defaultController->pushCurrent();
        }
        parent::setUp();
    }


    /**
     * Tests that reading mode persists between requests
     */
    public function testReadingPersistentWhenUseSessionTrue()
    {
        Config::modify()->set(Versioned::class, 'use_session', true);
        $testSession = new TestSession();
        $session = $testSession->session();
        $adminID = $this->logInWithPermission('ADMIN');
        // Set to stage
        Director::test('/?stage=Stage', null, $session);
        $this->assertEquals(
            'Stage.Stage',
            $session->get('readingMode'),
            'Check querystring changes reading mode to Stage'
        );
        Director::test('/', null, $session);
        $this->assertEquals(
            'Stage.Stage',
            $session->get('readingMode'),
            'Check that subsequent requests in the same session remain in Stage mode'
        );
        // Default stage stored anyway (in case default changes)
        Director::test('/?stage=Live', null, $session);
        $this->assertEquals(
            'Stage.Live',
            $session->get('readingMode'),
            'Check querystring changes reading mode to Live'
        );
        Director::test('/', null, $session);
        $this->assertEquals(
            'Stage.Live',
            $session->get('readingMode'),
            'Check that subsequent requests in the same session remain in Live mode'
        );
        // Test that session doesn't redundantly modify session stage without querystring args
        $testSession2 = new TestSession();
        $session2 = $testSession2->session();
        $this->logInAs($adminID);
        Director::test('/', null, $session2);
        $this->assertArrayNotHasKey('readingMode', $session2->changedData());
        Director::test('/?stage=Live', null, $session2);
        $this->assertArrayHasKey('readingMode', $session2->changedData());
        // Test choose_site_stage
        unset($_GET['stage']);
        unset($_GET['archiveDate']);
        $testSession3 = new TestSession();
        $session3 = $testSession3->session();
        $request = new HTTPRequest('GET', '/');
        $request->setSession($session3);
        $request->getSession()->set('readingMode', 'Stage.Stage');
        Versioned::choose_site_stage($request);
        $this->assertEquals('Stage.Stage', Versioned::get_reading_mode());
        $request->getSession()->set('readingMode', 'Archive.2014-01-01');
        Versioned::choose_site_stage($request);
        $this->assertEquals('Archive.2014-01-01', Versioned::get_reading_mode());
        $request->getSession()->clear('readingMode');
        Versioned::choose_site_stage($request);
        $this->assertEquals('Stage.Live', Versioned::get_reading_mode());
        // Ensure stage is reset to Live when logging out
        $request->getSession()->set('readingMode', 'Stage.Stage');
        Versioned::choose_site_stage($request);
        Injector::inst()->get(IdentityStore::class)->logOut($request);
        Versioned::choose_site_stage($request);
        $this->assertSame('Stage.Live', Versioned::get_reading_mode());
    }

    /**
     * Test that stage parameter is blocked by non-administrative users
     */
    public function testReadingModeSecurity()
    {
        $this->logOut();
        $session = Injector::inst()->create(Session::class, []);
        $result = Director::test('/?stage=Stage', null, $session);
        // Redirects to login page
        $this->assertEquals(302, $result->getStatusCode());
    }

    /**
     * Ensures that the latest version of a record is the expected value
     *
     * @param DataObject $record
     * @param int        $version
     */
    protected function assertRecordHasLatestVersion($record, $version)
    {
        $schema = DataObject::getSchema();
        foreach (ClassInfo::ancestry(get_class($record), true) as $class) {
            $table = $schema->tableName($class);
            $versionForClass = DB::prepared_query(
                $sql = "SELECT MAX(\"Version\") FROM \"{$table}_Versions\" WHERE \"RecordID\" = ?",
                [$record->ID]
            )->value();
            $this->assertEquals($version, $versionForClass, "That the table $table has the latest version $version");
        }
    }

    /**
     * Test that that stage a record was queried from cascades to child relations, even if the
     * global stage has changed
     */
    public function testStageCascadeOnRelations()
    {
        $origReadingMode = Versioned::get_reading_mode();

        // Stage record - 2 children
        Versioned::set_stage(Versioned::DRAFT);
        /** @var VersionedTest\TestObject $draftPage */
        $draftPage = $this->objFromFixture(VersionedTest\TestObject::class, 'page2');
        $draftPage->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertEquals(2, $draftPage->Children()->Count());

        // Live record - no children
        Versioned::set_stage(Versioned::LIVE);
        /** @var VersionedTest\TestObject $livePage */
        $livePage = $this->objFromFixture(VersionedTest\TestObject::class, 'page2');
        $this->assertEquals(0, $livePage->Children()->Count());

        // Validate that draft page still queries draft children even though global stage is live
        $this->assertEquals(2, $draftPage->Children()->Count());

        // Validate that live page still queries live children even though global stage is live
        Versioned::set_stage(Versioned::DRAFT);
        $this->assertEquals(0, $livePage->Children()->Count());

        Versioned::set_reading_mode($origReadingMode);
    }

    /**
     * Tests that multi-table dataobjects are correctly versioned
     */
    public function testWriteToStage()
    {
        // Test subclass with versioned extension directly added
        $record = VersionedTest\Subclass::create();
        $record->Title = "Test A";
        $record->ExtraField = "Test A";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 1);
        $record->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertRecordHasLatestVersion($record, 2);
        $record->Title = "Test A2";
        $record->ExtraField = "Test A2";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 3);

        // Test subclass without changes to base class
        $record = VersionedTest\Subclass::create();
        $record->ExtraField = "Test B";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 1);
        $record->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertRecordHasLatestVersion($record, 2);
        $record->ExtraField = "Test B2";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 3);

        // Test subclass without changes to sub class
        $record = VersionedTest\Subclass::create();
        $record->Title = "Test C";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 1);
        $record->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertRecordHasLatestVersion($record, 2);
        $record->Title = "Test C2";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 3);

        // Test subclass with versioned extension only added to the base clases
        /** @var VersionedTest\AnotherSubclass $record */
        $record = VersionedTest\AnotherSubclass::create();
        $record->Title = "Test A";
        $record->AnotherField = "Test A";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 1);
        $record->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertRecordHasLatestVersion($record, 2);
        $record->Title = "Test A2";
        $record->AnotherField = "Test A2";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 3);


        // Test subclass without changes to base class
        $record = VersionedTest\AnotherSubclass::create();
        $record->AnotherField = "Test B";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 1);
        $record->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertRecordHasLatestVersion($record, 2);
        $record->AnotherField = "Test B2";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 3);

        // Test subclass without changes to sub class
        $record = VersionedTest\AnotherSubclass::create();
        $record->Title = "Test C";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 1);
        $record->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertRecordHasLatestVersion($record, 2);
        $record->Title = "Test C2";
        $record->writeToStage(Versioned::DRAFT);
        $this->assertRecordHasLatestVersion($record, 3);
    }

    public function testVersionedHandlesRenamedDataObjectFields()
    {
        Config::modify()->merge(
            VersionedTest\RelatedWithoutversion::class,
            'db',
            [ "NewField" => "Varchar" ]
        );

        VersionedTest\RelatedWithoutversion::add_extension(Versioned::class);
        $this->resetDBSchema(true);
        $testData = new VersionedTest\RelatedWithoutversion();
        $testData->NewField = 'Test';
        $testData->write();
        $this->assertTrue(true, 'No exceptions were thrown');
    }

    public function testCanView()
    {
        $public1ID = $this->idFromFixture(VersionedTest\PublicStage::class, 'public1');
        $public2ID = $this->idFromFixture(VersionedTest\PublicViaExtension::class, 'public2');
        $privateID = $this->idFromFixture(VersionedTest\TestObject::class, 'page1');
        $singleID = $this->idFromFixture(VersionedTest\SingleStage::class, 'single');

        // Test that all (and only) public pages are viewable in stage mode
        $this->logOut();
        Versioned::set_stage(Versioned::DRAFT);
        /** @var VersionedTest\PublicStage $public1 */
        $public1 = Versioned::get_by_stage(VersionedTest\PublicStage::class, Versioned::DRAFT)
            ->byID($public1ID);
        $public2 = Versioned::get_by_stage(VersionedTest\PublicViaExtension::class, Versioned::DRAFT)
            ->byID($public2ID);
        /** @var VersionedTest\TestObject $private */
        $private = Versioned::get_by_stage(VersionedTest\TestObject::class, Versioned::DRAFT)
            ->byID($privateID);
        // Also test an object that has just a single-stage (eg. is only versioned)
        $single = Versioned::get_by_stage(VersionedTest\SingleStage::class, Versioned::DRAFT)
            ->byID($singleID);

        $this->assertTrue($public1->canView());
        $this->assertTrue($public2->canView());
        $this->assertFalse($private->canView());
        $this->assertTrue($single->canView());

        // Setting unsecured draft site should enable those pages to be visible on draft
        Versioned::set_draft_site_secured(false);
        $this->assertTrue($public1->canView());
        $this->assertTrue($public2->canView());
        $this->assertTrue($private->canView());
        $this->assertTrue($single->canView());
        Versioned::set_draft_site_secured(true);

        // Adjusting the current stage should not allow objects loaded in stage to be viewable
        Versioned::set_stage(Versioned::LIVE);
        $this->assertTrue($public1->canView());
        $this->assertTrue($public2->canView());
        $this->assertFalse($private->canView());
        $this->assertTrue($single->canView());

        // Writing the private page to live should be fine though
        $private->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $privateLive = Versioned::get_by_stage(VersionedTest\TestObject::class, Versioned::LIVE)
            ->byID($privateID);
        $this->assertTrue($private->canView());
        $this->assertTrue($privateLive->canView());

        // But if the private version becomes different to the live version, it's once again disallowed
        Versioned::set_stage(Versioned::DRAFT);
        $private->Title = 'Secret Title';
        $private->write();
        $this->assertFalse($private->canView());
        $this->assertTrue($privateLive->canView());

        // And likewise, viewing a live page (when mode is draft) should be ok
        Versioned::set_stage(Versioned::DRAFT);
        $this->assertFalse($private->canView());
        $this->assertTrue($privateLive->canView());

        // Logging in as admin should allow all permissions
        $this->logInWithPermission('ADMIN');
        Versioned::set_stage(Versioned::DRAFT);
        $this->assertTrue($public1->canView());
        $this->assertTrue($public2->canView());
        $this->assertTrue($private->canView());
        $this->assertTrue($single->canView());
    }

    public function testCanViewStage()
    {
        /** @var VersionedTest\PublicStage $public */
        $public = $this->objFromFixture(VersionedTest\PublicStage::class, 'public1');
        /** @var VersionedTest\TestObject $private */
        $private = $this->objFromFixture(VersionedTest\TestObject::class, 'page1');
        $this->logOut();
        Versioned::set_stage(Versioned::DRAFT);

        // Test that all (and only) public pages are viewable in stage mode
        // Unpublished records are not viewable in live regardless of permissions
        $this->assertTrue($public->canViewStage('Stage'));
        $this->assertFalse($private->canViewStage('Stage'));
        $this->assertFalse($public->canViewStage('Live'));
        $this->assertFalse($private->canViewStage('Live'));

        // Writing records to live should make both stage and live modes viewable
        $private->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $public->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
        $this->assertTrue($public->canViewStage('Stage'));
        $this->assertTrue($private->canViewStage('Stage'));
        $this->assertTrue($public->canViewStage('Live'));
        $this->assertTrue($private->canViewStage('Live'));

        // If the draft mode changes, the live mode remains public, although the updated
        // draft mode is secured for non-public records.
        $private->Title = 'Secret Title';
        $private->write();
        $public->Title = 'Public Title';
        $public->write();
        $this->assertTrue($public->canViewStage('Stage'));
        $this->assertFalse($private->canViewStage('Stage'));
        $this->assertTrue($public->canViewStage('Live'));
        $this->assertTrue($private->canViewStage('Live'));
    }

    /**
     * Values that are overwritten with null are saved to the _versions table correctly.
     */
    public function testWriteNullValueToVersion()
    {
        $record = VersionedTest\Subclass::create();
        $record->Title = "Test A";
        $record->write();

        /** @var VersionedTest\Subclass $version */
        $version = Versioned::get_latest_version($record->ClassName, $record->ID);

        $this->assertEquals(1, $version->Version);
        $this->assertEquals($record->Title, $version->Title);

        $record->Title = null;
        $record->write();

        $version = Versioned::get_latest_version($record->ClassName, $record->ID);

        $this->assertEquals(2, $version->Version);
        $this->assertEquals($record->Title, $version->Title);
    }

    public function testPublishSingle()
    {
        $createdPage = new VersionedTest\TestObject();
        $createdPage->Title = 'Title';
        $createdPage->write();

        $this->assertEquals(1, $createdPage->Version);
        $this->assertEquals(
            1,
            Versioned::get_versionnumber_by_stage(VersionedTest\TestObject::class, Versioned::DRAFT, $createdPage->ID)
        );
        $this->assertNull(
            Versioned::get_versionnumber_by_stage(VersionedTest\TestObject::class, Versioned::LIVE, $createdPage->ID)
        );

        // Publish creates new version and modifies local object safely
        $createdPage->publishSingle();
        $this->assertEquals(2, $createdPage->Version);
        $this->assertEquals(
            2,
            Versioned::get_versionnumber_by_stage(VersionedTest\TestObject::class, Versioned::DRAFT, $createdPage->ID)
        );
        $this->assertEquals(
            2,
            Versioned::get_versionnumber_by_stage(VersionedTest\TestObject::class, Versioned::LIVE, $createdPage->ID)
        );
    }


    public function testStageStates()
    {
        // newly created page
        $createdPage = new VersionedTest\TestObject();
        $createdPage->write();
        $this->assertTrue($createdPage->isOnDraft());
        $this->assertFalse($createdPage->isPublished());
        $this->assertTrue($createdPage->isOnDraftOnly());
        $this->assertTrue($createdPage->isModifiedOnDraft());

        // published page
        $publishedPage = new VersionedTest\TestObject();
        $publishedPage->write();
        $publishedPage->writeToStage(Versioned::LIVE);
        $this->assertTrue($publishedPage->isOnDraft());
        $this->assertTrue($publishedPage->isPublished());
        $this->assertTrue($publishedPage->isLiveVersion());
        $this->assertFalse($publishedPage->isOnDraftOnly());
        $this->assertFalse($publishedPage->isOnLiveOnly());
        $this->assertFalse($publishedPage->isModifiedOnDraft());

        // published page, deleted from stage
        $deletedFromDraftPage = new VersionedTest\TestObject();
        $deletedFromDraftPage->write();
        $deletedFromDraftPage->writeToStage(Versioned::LIVE);
        $deletedFromDraftPage->deleteFromStage('Stage');
        $this->assertFalse($deletedFromDraftPage->isArchived());
        $this->assertFalse($deletedFromDraftPage->isOnDraft());
        $this->assertTrue($deletedFromDraftPage->isPublished());
        $this->assertFalse($deletedFromDraftPage->isOnDraftOnly());
        $this->assertTrue($deletedFromDraftPage->isOnLiveOnly());
        $this->assertFalse($deletedFromDraftPage->isModifiedOnDraft());

        // published page, deleted from live
        $deletedFromLivePage = new VersionedTest\TestObject();
        $deletedFromLivePage->write();
        $deletedFromLivePage->writeToStage(Versioned::LIVE);
        $deletedFromLivePage->deleteFromStage('Live');
        $this->assertFalse($deletedFromLivePage->isArchived());
        $this->assertTrue($deletedFromLivePage->isOnDraft());
        $this->assertFalse($deletedFromLivePage->isPublished());
        $this->assertTrue($deletedFromLivePage->isOnDraftOnly());
        $this->assertFalse($deletedFromLivePage->isOnLiveOnly());
        $this->assertTrue($deletedFromLivePage->isModifiedOnDraft());

        // published page, deleted from both stages
        $deletedFromAllStagesPage = new VersionedTest\TestObject();
        $deletedFromAllStagesPage->write();
        $deletedFromAllStagesPage->writeToStage(Versioned::LIVE);
        $deletedFromAllStagesPage->doArchive();
        $this->assertTrue($deletedFromAllStagesPage->isArchived());
        $this->assertFalse($deletedFromAllStagesPage->isOnDraft());
        $this->assertFalse($deletedFromAllStagesPage->isPublished());
        $this->assertFalse($deletedFromAllStagesPage->isOnDraftOnly());
        $this->assertFalse($deletedFromAllStagesPage->isOnLiveOnly());
        $this->assertFalse($deletedFromAllStagesPage->isModifiedOnDraft());

        // published page, modified
        $modifiedOnDraftPage = new VersionedTest\TestObject();
        $modifiedOnDraftPage->write();
        $modifiedOnDraftPage->writeToStage(Versioned::LIVE);
        $modifiedOnDraftPage->Content = 'modified';
        $modifiedOnDraftPage->write();
        $this->assertFalse($modifiedOnDraftPage->isArchived());
        $this->assertFalse($modifiedOnDraftPage->isLiveVersion());
        $this->assertTrue($modifiedOnDraftPage->isLatestDraftVersion());
        $this->assertTrue($modifiedOnDraftPage->isOnDraft());
        $this->assertTrue($modifiedOnDraftPage->isPublished());
        $this->assertFalse($modifiedOnDraftPage->isOnDraftOnly());
        $this->assertFalse($modifiedOnDraftPage->isOnLiveOnly());
        $this->assertTrue($modifiedOnDraftPage->isModifiedOnDraft());
    }

    public function testAuthor()
    {
        $record = new VersionedTest\TestObject();
        $record->write();

        $versions = $record->Versions();
        $latestVersion = $versions->last();

        $author = $latestVersion->Author();
        $this->assertNotEmpty($author);
        // See: SapphireTest::createMemberWithPermission()
        $this->assertSame('ADMIN@example.org', $author->Email);
    }

    public function testPublisher()
    {
        $record = new VersionedTest\TestObject();
        $record->write();
        $record->publishRecursive();

        $versions = Versioned::get_all_versions(get_class($record), $record->ID);
        $latestVersion = $versions->last();

        $publisher = $latestVersion->Publisher();
        $this->assertNotEmpty($publisher);
        // See: SapphireTest::createMemberWithPermission()
        $this->assertSame('ADMIN@example.org', $publisher->Email);
    }

    /**
     * Test writeWithoutVersion, both direct calls and calls from within onAfterPublish
     */
    public function testWriteWithoutVersion()
    {
        // First, try the write-without-version outside of onAfterPublish
        $record = new VersionedTest\TestObject();
        $record->Name = 'First version';
        $record->write();

        $record->Name = 'Second version original';
        $record->write();

        $record->Name = 'Second version new';

        $record->writeWithoutVersion();

        // The new data is written to the main table...
        $this->assertEquals('Second version new', VersionedTest\TestObject::get()->byID($record->ID)->Name);

        // ...however the versions list has the original value
        $this->assertEquals(
            [
                1 => 'First version',
                2 => 'Second version original',
            ],
            $record->Versions()->map('Version', 'Name')->toArray()
        );


        // Then try within onAfterPublish
        $record = new VersionedTest\TestObject();
        $record->Name = 'First version';
        $record->write();

        $record->Name = 'Second version original';
        $record->write();

        VersionedTest\TestObject::$setNameWithoutVersionAfterPublish = 'Second version - after publish';
        $record->publishRecursive();

        // The new data is written to the main table...
        $this->assertEquals('Second version - after publish', VersionedTest\TestObject::get()->byID($record->ID)->Name);

        // ...however the versions list has the original value
        // Note that publication creates a new version
        $versions = $record->Versions()->map('Version', 'Name')->toArray();
        $this->assertEquals(
            [
                1 => 'First version',
                2 => 'Second version original',
                3 => 'Second version original',
            ],
            $versions
        );

        // The second version has WasPublished = true
        $versions = $record->Versions()->map('Version', 'WasPublished')->toArray();
        $this->assertEquals(
            [
                1 => 0,
                2 => 0,
                3 => 1,
            ],
            $versions
        );
    }

    public function testArchivedEntries()
    {
        // create a new record and save it
        $record = new VersionedTest\TestObject();
        $record->Title = 'My record';
        $record->write();

        // publish it
        $record->publishSingle();

        // then archive it
        $record->doArchive();

        // ensure the version entries are correct
        $versions = Versioned::get_all_versions(get_class($record), $record->ID)->toArray();
        $this->assertCount(3, $versions, 'All versions should be retrieved');

        /** @var TestObject $createdVersion */
        $createdVersion = $versions[0];
        $this->assertEquals(1, $createdVersion->WasDraft, 'Created version should be draft');
        $this->assertEquals(0, $createdVersion->WasPublished, 'Created version should not be published');
        $this->assertEquals(0, $createdVersion->WasDeleted, 'Created version should not be deleted');

        /** @var TestObject $publishedVersion */
        $publishedVersion = $versions[1];
        $this->assertEquals(1, $publishedVersion->WasPublished, 'Published version should be published');

        /** @var TestObject $archivedVersion */
        $archivedVersion = $versions[2];
        $this->assertEquals(true, $archivedVersion->isArchived(), 'Archived entry should be included in version list');
        $this->assertEquals('My record', $archivedVersion->Title, 'Archived entry fields should be preserved');
    }

    public function testLiveObjectDeletedOnUnpublish()
    {
        /** @var VersionedTest\TestObject|Versioned $obj */
        $obj = new VersionedTest\TestObject();

        // publish
        $obj->Name = 'First name';
        $obj->publishSingle();

        // put into a modified state
        $obj->Name = 'Second name';
        $obj->write();

        $obj->doUnpublish();
        $this->assertEquals('First name', VersionedTest\TestObject::$nameValueOfObjectJustDeleted);
    }

    public static function provideUpdateStatusFlags(): array
    {
        return [
            'new record no status' => [
                'status' => 'new',
                'expected' => [],
            ],
            'saved to draft' => [
                'status' => 'draft',
                'expected' => [
                    'addedtodraft' => [
                        'text' => 'Draft',
                        'title' => 'Item has not been published yet',
                    ],
                ],
            ],
            'saved and published' => [
                'status' => 'published',
                'expected' => [],
            ],
            'published but deleted on draft' => [
                'status' => 'published only',
                'expected' => [
                    'removedfromdraft' => [
                        'text' => 'On live only',
                        'title' => 'Item is published, but has been deleted from draft',
                    ],
                ],
            ],
            'published but modified on draft' => [
                'status' => 'modified',
                'expected' => [
                    'modified' => [
                        'text' => 'Modified',
                        'title' => 'Item has unpublished changes',
                    ],
                ],
            ],
            'archived' => [
                'status' => 'archived',
                'expected' => [
                    'archived' => [
                        'text' => 'Archived',
                        'title' => 'Item is removed from draft and live',
                    ],
                ],
            ],
        ];
    }

    #[DataProvider('provideUpdateStatusFlags')]
    public function testUpdateStatusFlags(string $status, array $expected): void
    {
        /** @var VersionedTest\TestObject&Versioned */
        $record = new VersionedTest\TestObject();

        switch ($status) {
            case 'new':
                // no-op
                break;
            case 'draft':
                $record->write();
                break;
            case 'published':
                $record->write();
                $record->publishSingle();
                break;
            case 'published only':
                $record->write();
                $record->publishSingle();
                $record->deleteFromStage(Versioned::DRAFT);
                break;
            case 'modified':
                $record->write();
                $record->publishSingle();
                $record->Name = 'modified record';
                $record->write();
                break;
            case 'archived':
                $record->write();
                $record->publishSingle();
                $record->doArchive();
                break;
            default:
                throw new LogicException("Status $status not accounted for");
        }

        $this->assertSame($expected, $record->getStatusFlags());
    }

    public static function provideGetByStage(): array
    {
        return [
            'draft only' => [
                'stage' => Versioned::DRAFT,
                'expected' => [
                    'draft only1',
                    'draft only2',
                    'published1',
                    'published2',
                    'modified1',
                    'modified2',
                ],
            ],
            'published' => [
                'stage' => Versioned::LIVE,
                'expected' => [
                    'published1',
                    'published2',
                    'published3',
                    'published4',
                    'deleted on draft1',
                    'deleted on draft2',
                ],
            ],
        ];
    }

    #[DataProvider('provideGetByStage')]
    public function testGetByStage(string $stage, array $expected): void
    {
        $this->prepareRecordsForVersionTests();
        $results = Versioned::get_by_stage(VersionedTest\NoFixtureModel::class, $stage);
        $this->assertSame($expected, $results->column('Title'));
    }

    public static function provideUpdateListToAlsoIncludeStage(): array
    {
        return [
            'draft ends with 1' => [
                'stage' => Versioned::DRAFT,
                'filter' => [
                    'Title:EndsWith' => '1',
                ],
                'expected' => [
                    'draft only1',
                    'published1',
                    'modified1',
                ],
            ],
            'draft ends with 2' => [
                'stage' => Versioned::DRAFT,
                'filter' => [
                    'Title:EndsWith:not' => '1',
                ],
                'expected' => [
                    'draft only2',
                    'published2',
                    'modified2',
                ],
            ],
            'live ends with 1' => [
                'stage' => Versioned::LIVE,
                'filter' => [
                    'Title:EndsWith' => '1',
                ],
                'expected' => [
                    'published1',
                    'deleted on draft1',
                ],
            ],
            'live ends with 2' => [
                'stage' => Versioned::LIVE,
                'filter' => [
                    'Title:EndsWith:not' => '1',
                ],
                'expected' => [
                    'published2',
                    'published3',
                    'published4',
                    'deleted on draft2',
                ],
            ],
        ];
    }

    #[DataProvider('provideUpdateListToAlsoIncludeStage')]
    public function testUpdateListToAlsoIncludeStage(string $stage, array $filter, array $expected): void
    {
        $this->prepareRecordsForVersionTests();
        $list = VersionedTest\NoFixtureModel::get()->filter($filter);
        $results = Versioned::updateListToAlsoIncludeStage($list, $stage);
        $this->assertSame($expected, $results->column('Title'));
    }

    public function testGetIncludingDeleted(): void
    {
        // @TODO make sure this is at least as robust as the old test with this name
        $expected = [
            'draft only1',
            'draft only2',
            'published1',
            'published2',
            'modified1',
            'modified2',
            'archived1',
            'archived2',
            'deleted on draft1',
            'deleted on draft2',
        ];

        $this->prepareRecordsForVersionTests();
        $results = Versioned::get_including_deleted(VersionedTest\NoFixtureModel::class);
        $this->assertSame($expected, $results->column('Title'));
    }

    public static function provideUpdateListToAlsoIncludeDeleted(): array
    {
        return [
            [
                'filter' => [
                    'Title:EndsWith' => '1',
                ],
                'expected' => [
                    'draft only1',
                    'published1',
                    'modified1',
                    'archived1',
                    'deleted on draft1',
                ],
            ],
            [
                'filter' => [
                    'Title:EndsWith:not' => '1',
                ],
                'expected' => [
                    'draft only2',
                    'published2',
                    'modified2',
                    'archived2',
                    'deleted on draft2',
                ],
            ],
        ];
    }

    #[DataProvider('provideUpdateListToAlsoIncludeDeleted')]
    public function testUpdateListToAlsoIncludeDeleted(array $filter, array $expected): void
    {
        $this->prepareRecordsForVersionTests();
        $list = VersionedTest\NoFixtureModel::get()->filter($filter);
        $results = Versioned::updateListToAlsoIncludeDeleted($list);
        $this->assertSame($expected, $results->column('Title'));
    }

    public function testGetRemovedFromDraft(): void
    {
        $expected = [
            'archived1',
            'archived2',
            'deleted on draft1',
            'deleted on draft2',
        ];

        $this->prepareRecordsForVersionTests();
        $results = Versioned::getRemovedFromDraft(VersionedTest\NoFixtureModel::class);
        $this->assertSame($expected, $results->column('Title'));
    }

    public static function provideUpdateListToOnlyIncludeRemovedFromDraft(): array
    {
        return [
            [
                'filter' => [
                    'Title:EndsWith' => '1',
                ],
                'expected' => [
                    'archived1',
                    'deleted on draft1',
                ],
            ],
            [
                'filter' => [
                    'Title:EndsWith:not' => '1',
                ],
                'expected' => [
                    'archived2',
                    'deleted on draft2',
                ],
            ],
        ];
    }

    #[DataProvider('provideUpdateListToOnlyIncludeRemovedFromDraft')]
    public function testUpdateListToOnlyIncludeRemovedFromDraft(array $filter, array $expected): void
    {
        $this->prepareRecordsForVersionTests();
        $list = VersionedTest\NoFixtureModel::get()->filter($filter);
        $results = Versioned::updateListToOnlyIncludeRemovedFromDraft($list);
        $this->assertSame($expected, $results->column('Title'));
    }

    public function testGetArchivedOnly(): void
    {
        $expected = [
            'archived1',
            'archived2',
        ];

        $this->prepareRecordsForVersionTests();
        $results = Versioned::getArchivedOnly(VersionedTest\NoFixtureModel::class);
        $this->assertSame($expected, $results->column('Title'));
    }


    public static function provideUpdateListToOnlyIncludeArchived(): array
    {
        return [
            [
                'filter' => [
                    'Title:EndsWith' => '1',
                ],
                'expected' => [
                    'archived1',
                ],
            ],
            [
                'filter' => [
                    'Title:EndsWith:not' => '1',
                ],
                'expected' => [
                    'archived2',
                ],
            ],
        ];
    }

    #[DataProvider('provideUpdateListToOnlyIncludeArchived')]
    public function testUpdateListToOnlyIncludeArchived(array $filter, array $expected): void
    {
        $this->prepareRecordsForVersionTests();
        $list = VersionedTest\NoFixtureModel::get()->filter($filter);
        $results = Versioned::updateListToOnlyIncludeArchived($list);
        $this->assertSame($expected, $results->column('Title'));
    }

    public function testDataListCacheBetweenStages(): void
    {
        $obj = $this->objFromFixture(VersionedTest\TestObject::class, 'page1');
        $obj->Name = 'Published';
        $obj->write();
        $obj->publishSingle();
        $obj->Name = 'Draft';
        $obj->write();
        DataList::reset();

        Versioned::set_stage(Versioned::DRAFT);
        $draftRecord = VersionedTest\TestObject::get()->setUseCache(true)->byID($obj->ID);
        $draftCachedRecord = VersionedTest\TestObject::get()->setUseCache(true)->byID($obj->ID);
        // Records are identical instances, i.e. we're getting the cached record not fetching a new one
        $this->assertSame($draftRecord, $draftCachedRecord);
        $this->assertSame('Draft', $draftCachedRecord->Name);

        Versioned::set_stage(Versioned::LIVE);
        $publishedRecord = VersionedTest\TestObject::get()->setUseCache(true)->byID($obj->ID);
        $publishedCachedRecord = VersionedTest\TestObject::get()->setUseCache(true)->byID($obj->ID);
        // Records are identical instances, i.e. we're getting the cached record not fetching a new one
        $this->assertSame($publishedRecord, $publishedCachedRecord);
        $this->assertSame('Published', $publishedCachedRecord->Name);
        // Records between stages are NOT identical instances (i.e. it's a separate cache)
        $this->assertNotSame($draftCachedRecord, $publishedCachedRecord);

        // Make sure the above worked because cache is segmented, NOT because changing stages invalidates cache
        Versioned::set_stage(Versioned::DRAFT);
        $draftCachedRecord = VersionedTest\TestObject::get()->setUseCache(true)->byID($obj->ID);
        $this->assertSame($draftRecord, $draftCachedRecord);
    }

    public function testDataListCacheNotAffectedForUnversioned(): void
    {
        $obj = new VersionedTest\UnversionedWithField();
        $obj->Version = 'Published';
        $obj->write();
        $obj->publishRecursive();
        $obj->Version = 'Draft';
        $obj->write();
        DataList::reset();

        Versioned::set_stage(Versioned::DRAFT);
        $draftRecord = VersionedTest\UnversionedWithField::get()->setUseCache(true)->byID($obj->ID);
        $draftCachedRecord = VersionedTest\UnversionedWithField::get()->setUseCache(true)->byID($obj->ID);
        // Records are identical instances, i.e. we're getting the cached record not fetching a new one
        $this->assertSame($draftRecord, $draftCachedRecord);
        $this->assertSame('Draft', $draftCachedRecord->Version);

        Versioned::set_stage(Versioned::LIVE);
        $publishedCachedRecord = VersionedTest\UnversionedWithField::get()->setUseCache(true)->byID($obj->ID);
        // Records are identical instances, i.e. we're getting the cached record not fetching a new one
        $this->assertSame($draftCachedRecord, $publishedCachedRecord);
        $this->assertSame('Draft', $publishedCachedRecord->Version);
    }

    /**
     * Prepares records in a bunch of different versioned states.
     *
     * We avoid using fixtures here because we're interested explicitly in how records in version tables interact with these methods.
     * Using fixtures would mean we have to perform most of these operations in PHP anyway, with a little less control since some steps
     * would be done before we get to touch the records.
     */
    private function prepareRecordsForVersionTests(): void
    {
        // Make some records that will only be on draft
        $draftRecord1 = new VersionedTest\NoFixtureModel();
        $draftRecord1->Title = 'draft only1';
        $draftRecord1->write();
        $draftRecord2 = new VersionedTest\NoFixtureModel();
        $draftRecord2->Title = 'draft only2';
        $draftRecord2->write();
        // Make some records that will be published (live)
        $publishedRecord1 = new VersionedTest\NoFixtureModel();
        $publishedRecord1->Title = 'published1';
        $publishedRecord1->write();
        $publishedRecord1->publishSingle();
        $publishedRecord2 = new VersionedTest\NoFixtureModel();
        $publishedRecord2->Title = 'published2';
        $publishedRecord2->write();
        $publishedRecord2->publishSingle();
        // Make some records to be "modified on draft"
        $modifiedRecord1 = new VersionedTest\NoFixtureModel();
        $modifiedRecord1->Title = 'published3';
        $modifiedRecord1->write();
        $modifiedRecord1->publishSingle();
        $modifiedRecord1->Title = 'modified1';
        $modifiedRecord1->write();
        $modifiedRecord2 = new VersionedTest\NoFixtureModel();
        $modifiedRecord2->Title = 'published4';
        $modifiedRecord2->write();
        $modifiedRecord2->publishSingle();
        $modifiedRecord2->Title = 'modified2';
        $modifiedRecord2->write();
        // Make some records to be archived
        $archivedRecord1 = new VersionedTest\NoFixtureModel();
        $archivedRecord1->Title = 'archived1';
        $archivedRecord1->write();
        $archivedRecord1->publishSingle();
        $archivedRecord1->doArchive();
        $archivedRecord2 = new VersionedTest\NoFixtureModel();
        $archivedRecord2->Title = 'archived2';
        $archivedRecord2->write();
        $archivedRecord2->publishSingle();
        $archivedRecord2->doArchive();
        // Make some records to be on LIVE but not on DRAFT
        $noDraftRecord1 = new VersionedTest\NoFixtureModel();
        $noDraftRecord1->Title = 'deleted on draft1';
        $noDraftRecord1->write();
        $noDraftRecord1->publishSingle();
        $noDraftRecord1->deleteFromStage(Versioned::DRAFT);
        $noDraftRecord2 = new VersionedTest\NoFixtureModel();
        $noDraftRecord2->Title = 'deleted on draft2';
        $noDraftRecord2->write();
        $noDraftRecord2->publishSingle();
        $noDraftRecord2->deleteFromStage(Versioned::DRAFT);
    }

    /**
     * Test there are no exceptions with versioned actions on a model with a generated column
     */
    #[DoesNotPerformAssertions]
    public function testVersionWorksWithGeneratedColumns(): void
    {
        // Create new record
        $record = new TestGeneratedColumns(['BaseField' => 'a value']);
        $record->write();
        // Publish
        $record->publishSingle();
        // Update draft
        $record->BaseField = 'Second Value';
        $record->write();
        // Unpublish
        $record->doUnpublish();
        // Archive
        $record->doArchive();
        // Restore
        RestoreAction::restore($record);
    }

    public function testIsLiveVersionForVersionedWithoutStages()
    {
        // Create a new SingleStage object (versioned without stages)
        $object = new VersionedTest\SingleStage();
        $object->Name = 'Test Object';
        $object->write();
        // Should always return true for isLiveVersion()
        $this->assertTrue($object->isLiveVersion());
        // Modify and write again
        $object->Name = 'Modified Object';
        $object->write();
        // Should still return true even after modification
        $this->assertTrue($object->isLiveVersion());
    }
}
