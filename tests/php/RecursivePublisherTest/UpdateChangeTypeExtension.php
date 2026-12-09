<?php

namespace SilverStripe\Versioned\Tests\RecursivePublisherTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Extension for RecursivePublisher. Calls are recorded, and a callback can change the change type.
 */
class UpdateChangeTypeExtension extends Extension implements TestOnly
{
    /**
     * @var array<array{type: string, class: string, id: int, isRoot: bool}>
     */
    public static array $calls = [];

    /**
     * @var callable|null Receives (type, class, id, isRoot) and returns the new type
     */
    public static $callback = null;

    public static function reset(): void
    {
        static::$calls = [];
        static::$callback = null;
    }

    protected function updateChangeType(
        string &$type,
        $draftVersion,
        $liveVersion,
        string $class,
        int $id,
        bool $isRoot
    ): void {
        static::$calls[] = ['type' => $type, 'class' => $class, 'id' => $id, 'isRoot' => $isRoot];
        if (static::$callback) {
            $type = (static::$callback)($type, $class, $id, $isRoot);
        }
    }
}
