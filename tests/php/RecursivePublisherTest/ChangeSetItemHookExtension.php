<?php

namespace SilverStripe\Versioned\Tests\RecursivePublisherTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Extension for ChangeSetItem. Counts how often the updateChangeType hook runs.
 */
class ChangeSetItemHookExtension extends Extension implements TestOnly
{
    public static int $calls = 0;

    protected function updateChangeType(string &$type, $draftVersion, $liveVersion): void
    {
        static::$calls++;
    }
}
