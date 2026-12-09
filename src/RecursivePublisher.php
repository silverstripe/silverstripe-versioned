<?php

namespace SilverStripe\Versioned;

use BadMethodCallException;
use LogicException;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\UnexpectedDataException;

/**
 * Publishes a record and its owned records without ChangeSet or ChangeSetItem records.
 *
 * {@see ChangeSetItem} uses the same per-record logic, so a campaign publish and a recursive publish
 * change the same records.
 *
 * Extensions can change the type of change for a record with an updateChangeType() method.
 * The method has these parameters:
 * - string &$type: one of the CHANGE_* constants
 * - int|null $draftVersion
 * - int|null $liveVersion
 * - string $class: the base class of the record
 * - int $id
 * - bool $isRoot: true for the record being published, false for the records it owns
 *
 * Extensions can react to a publish with an onAfterPublishRecords() method. It runs after the publish
 * transaction ends, so an exception from it does not undo the publish. It does not run when
 * RecursivePublishable.create_inferred_changesets is true. The method has these parameters:
 * - DataObject $root: the record being published
 * - array<int, array{record: DataObject, changeType: string}> $changes: one item for each record that
 *   was checked, $root first. Records with no change are included. 'changeType' is one of the CHANGE_*
 *   constants. Unversioned records always have CHANGE_NONE. The first item's 'record' is $root.
 *   Records that are unlinked on live because they are no longer owned are not included.
 */
class RecursivePublisher
{
    use Injectable;
    use Extensible;

    /** Represents a record that has no change to publish. */
    public const CHANGE_NONE = 'none';

    /** Represents a record that was never published. */
    public const CHANGE_CREATED = 'created';

    /** Represents a record that has changed since it was published. */
    public const CHANGE_MODIFIED = 'modified';

    /** Represents a record that was deleted in draft. */
    public const CHANGE_DELETED = 'deleted';

    /**
     * Publish a record and all records it owns. Unchanged records are skipped.
     * A record that was deleted in draft is removed from live, with its cascade_deletes records.
     * Records that are no longer owned are unlinked on live.
     *
     * @return bool Always true. Failures throw an exception.
     * @throws BadMethodCallException
     */
    public function publish(DataObject $root): bool
    {
        if (!$root->isInDB()) {
            throw new BadMethodCallException('Items must be saved before they can be published');
        }

        $changes = [];
        DB::get_conn()->withTransaction(function () use ($root, &$changes) {
            $rootChangeType = $this->getChangeType($root->baseClass(), $root->ID, true);
            $records = $this->findRecords($root, $rootChangeType);

            // Publish each record. This is not recursive, because all records are in the list.
            foreach ($records as $record) {
                $class = $record->baseClass();
                if ($record === $root) {
                    $changeType = $rootChangeType;
                } else {
                    $changeType = $this->getChangeType($class, $record->ID, false);
                }
                $this->enactChange($class, $record->ID, $changeType);
                $changes[] = ['record' => $record, 'changeType' => $changeType];
            }

            // Unlink records that are no longer owned. This is safer than deleting them from live.
            foreach ($records as $record) {
                $this->unlinkDisownedObjects($record->baseClass(), $record->ID);
            }
        });

        $this->extend('onAfterPublishRecords', $root, $changes);

        return true;
    }

    /**
     * Find the root record and all records it owns. The root record is first.
     *
     * @return DataObject[] Records keyed by base class and ID
     */
    private function findRecords(DataObject $root, string $rootChangeType): array
    {
        $class = $root->baseClass();
        $records = [$this->getKey($class, $root->ID) => $root];
        foreach ($this->findReferenced($class, $root->ID, $rootChangeType) as $referenced) {
            $key = $this->getKey($referenced->baseClass(), $referenced->ID);
            if (!isset($records[$key])) {
                $records[$key] = $referenced;
            }
        }
        return $records;
    }

    /**
     * Find the records that must change when a record changes.
     *
     * @internal Shared with {@see ChangeSetItem}
     * @param string $changeType The change type of the record, see the CHANGE_* constants
     * @return SS_List<DataObject>
     * @throws UnexpectedDataException
     */
    public function findReferenced(string $class, int $id, string $changeType): SS_List
    {
        $liveRecord = $this->getRecordInStage($class, $id, Versioned::LIVE);

        // For unversioned records, return all owned records
        if (!$this->isVersioned($class)) {
            return $liveRecord->findOwned();
        }

        // If the record is deleted in draft, recursively delete live records on publish
        if ($changeType === RecursivePublisher::CHANGE_DELETED) {
            if (!$liveRecord) {
                return ArrayList::create();
            }
            return $liveRecord->findCascadeDeletes(true);
        }

        // Include all owned records for publish
        $draftRecord = $this->getRecordInStage($class, $id, Versioned::DRAFT);
        if (!$draftRecord) {
            return ArrayList::create();
        }
        $references = $draftRecord->findOwned();

        // Include live-only records from cascade_deletes, to complete partially unpublished sets
        if ($liveRecord) {
            foreach ($liveRecord->findCascadeDeletes(true) as $next) {
                /** @var Versioned|DataObject $next */
                if ($next->hasExtension(Versioned::class) && $next->hasStages() && $next->isOnLiveOnly()) {
                    $draftRecord->mergeRelatedObjects($references, [$next]);
                }
            }
        }
        return $references;
    }

    /**
     * Get the type of change from the draft and live versions of a record.
     * Runs the updateChangeType extension hook, see the class docblock.
     *
     * @throws UnexpectedDataException
     */
    private function getChangeType(string $class, int $id, bool $isRoot): string
    {
        $this->assertClassExists($class);
        if (!$this->isVersioned($class)) {
            return RecursivePublisher::CHANGE_NONE;
        }

        $draftVersion = Versioned::get_versionnumber_by_stage($class, Versioned::DRAFT, $id, false);
        $liveVersion = Versioned::get_versionnumber_by_stage($class, Versioned::LIVE, $id, false);
        $type = $this->getChangeTypeForVersions($draftVersion, $liveVersion);
        $this->extend('updateChangeType', $type, $draftVersion, $liveVersion, $class, $id, $isRoot);
        return $type;
    }

    /**
     * Compare a draft and a live version number.
     *
     * @internal Shared with {@see ChangeSetItem}
     * @param int|string|null $draftVersion
     * @param int|string|null $liveVersion
     */
    public function getChangeTypeForVersions($draftVersion, $liveVersion): string
    {
        if ($draftVersion == $liveVersion) {
            return RecursivePublisher::CHANGE_NONE;
        }
        if (!$liveVersion) {
            return RecursivePublisher::CHANGE_CREATED;
        }
        if (!$draftVersion) {
            return RecursivePublisher::CHANGE_DELETED;
        }
        return RecursivePublisher::CHANGE_MODIFIED;
    }

    /**
     * Apply a change to a single record. This is not recursive.
     *
     * @internal Shared with {@see ChangeSetItem}
     * @throws LogicException
     */
    public function enactChange(string $class, int $id, string $changeType): void
    {
        switch ($changeType) {
            case RecursivePublisher::CHANGE_NONE:
                break;
            case RecursivePublisher::CHANGE_DELETED:
                $this->getRecordInStage($class, $id, Versioned::LIVE)->deleteFromStage(Versioned::LIVE);
                break;
            case RecursivePublisher::CHANGE_MODIFIED:
            case RecursivePublisher::CHANGE_CREATED:
                $this->getRecordInStage($class, $id, Versioned::DRAFT)->publishSingle();
                break;
            default:
                throw new LogicException("Invalid change type: {$changeType}");
        }
    }

    /**
     * Unlink records that a record owned before but does not own now.
     */
    private function unlinkDisownedObjects(string $class, int $id): void
    {
        $object = $this->getRecordInStage($class, $id, Versioned::DRAFT);
        if ($object) {
            $object->unlinkDisownedObjects($object, Versioned::LIVE);
        }
    }

    /**
     * Find a record in a stage. Unversioned records have no stages, so this ignores the stage for them.
     *
     * @return DataObject|Versioned|RecursivePublishable|null
     * @throws UnexpectedDataException
     */
    private function getRecordInStage(string $class, int $id, string $stage): ?DataObject
    {
        $this->assertClassExists($class);
        if (!$this->isVersioned($class)) {
            return DataObject::get($class)->setUseCache(true)->byID($id);
        }
        return Versioned::get_by_stage($class, $stage)->byID($id);
    }

    private function isVersioned(string $class): bool
    {
        /** @var Versioned|DataObject $singleton */
        $singleton = DataObject::singleton($class);
        return $singleton->hasExtension(Versioned::class) && $singleton->hasStages();
    }

    private function getKey(string $class, int $id): string
    {
        return $class . '.' . $id;
    }

    /**
     * @throws UnexpectedDataException
     */
    private function assertClassExists(string $class): void
    {
        if (!class_exists($class)) {
            throw new UnexpectedDataException("Invalid Class '{$class}'");
        }
    }
}
