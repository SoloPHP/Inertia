<?php

declare(strict_types=1);

namespace Solo\Inertia\Internal;

use BackedEnum;
use JsonException;
use JsonSerializable;
use ReflectionClass;
use stdClass;
use UnitEnum;

/**
 * Prepare resolved props and flash for the client's BigInt reviver.
 *
 * @internal
 */
final class BigIntegers
{
    private const int MAX_SAFE = 9_007_199_254_740_991;

    /** @var array<int, true> Objects on the current path, excluding completed sibling branches */
    private array $ancestors = [];

    /** @var array<class-string, bool> */
    private static array $plainClasses = [];

    public function encode(mixed $value, int $depth = 0): mixed
    {
        if (is_int($value) && ($value > self::MAX_SAFE || $value < -self::MAX_SAFE)) {
            return ['$bigint' => (string) $value];
        }
        if (!is_array($value) && !is_object($value)) {
            return $value;
        }
        if ($depth >= Json::DEPTH) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }
        if (is_array($value)) {
            return $this->encodeArray($value, $depth);
        }

        $id = spl_object_id($value);
        if (isset($this->ancestors[$id])) {
            throw new JsonException('Recursion detected', JSON_ERROR_RECURSION);
        }
        $this->ancestors[$id] = true;
        try {
            if ($value instanceof JsonSerializable) {
                // As json_encode does: the result takes the object's place, at the same depth,
                // and an object that serializes to itself is written by its public properties.
                $serialized = $value->jsonSerialize();
                if ($serialized !== $value) {
                    return $this->encode($serialized, $depth);
                }
            } elseif ($value instanceof BackedEnum) {
                return $this->encode($value->value, $depth);
            } elseif ($value instanceof UnitEnum || !$this->isPlain($value)) {
                return $value;
            }

            $vars = get_object_vars($value);
            $encoded = $this->encodeArray($vars, $depth);

            return $encoded === $vars ? $value : (object) $encoded;
        } finally {
            unset($this->ancestors[$id]);
        }
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private function encodeArray(array $values, int $depth): array
    {
        // Copy-on-write: only an array with a changed value is copied.
        foreach ($values as $key => $value) {
            $encoded = $this->encode($value, $depth + 1);
            if ($encoded !== $value) {
                $values[$key] = $encoded;
            }
        }

        return $values;
    }

    /** Built-in classes and their subclasses can have custom JSON handlers, e.g. DateTime. */
    private function isPlain(object $object): bool
    {
        if ($object instanceof stdClass) {
            return true;
        }
        $name = $object::class;
        if (isset(self::$plainClasses[$name])) {
            return self::$plainClasses[$name];
        }

        $class = new ReflectionClass($object);
        while (!$class->isInternal() && $parent = $class->getParentClass()) {
            $class = $parent;
        }

        return self::$plainClasses[$name] = !$class->isInternal();
    }
}
