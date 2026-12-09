<?php

namespace SilverStripe\Versioned\Tests\PublishRecursive;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Records calls to the publishRecursive() hooks.
 */
class PublishHooksExtension extends Extension implements TestOnly
{
    /**
     * @var string[]
     */
    public static array $calls = [];

    public static function reset(): void
    {
        static::$calls = [];
    }

    protected function onBeforePublishRecursive($original): void
    {
        static::$calls[] = 'before';
    }

    protected function onAfterPublishRecursive($original): void
    {
        static::$calls[] = 'after';
    }
}
