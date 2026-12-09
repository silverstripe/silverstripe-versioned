<?php

namespace SilverStripe\Versioned\Tests\RecursivePublisherTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;

/**
 * Extension for RecursivePublisher. Records calls to the onAfterPublishRecords hook.
 */
class AfterPublishExtension extends Extension implements TestOnly
{
    /**
     * @var array<array{root: DataObject, changes: array, transactionDepth: int}>
     */
    public static array $calls = [];

    public static function reset(): void
    {
        static::$calls = [];
    }

    protected function onAfterPublishRecords(DataObject $root, array $changes): void
    {
        static::$calls[] = [
            'root' => $root,
            'changes' => $changes,
            'transactionDepth' => DB::get_conn()->transactionDepth(),
        ];
    }
}
