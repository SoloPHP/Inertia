<?php

declare(strict_types=1);

namespace Solo\Inertia;

use InvalidArgumentException;

/** A live subscription channel. The client transport adds any prefix its broadcaster needs. */
final readonly class LiveChannel
{
    /** The type is public, private, presence or encrypted-private. */
    public function __construct(public string $name, public string $type = 'public')
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A live channel needs a name');
        }
        if (!in_array($type, ['public', 'private', 'presence', 'encrypted-private'], true)) {
            throw new InvalidArgumentException("Unknown live channel type $type");
        }
    }
}
