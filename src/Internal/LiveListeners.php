<?php

declare(strict_types=1);

namespace Solo\Inertia\Internal;

use BackedEnum;
use LogicException;
use ReflectionClass;
use Solo\Inertia\LiveChannel;
use Solo\Inertia\Prop;
use Throwable;
use UnitEnum;

/**
 * Resolve event declarations only when the response includes their listeners.
 *
 * @internal
 */
final class LiveListeners
{
    /**
     * @return list<array{channel: array{name: string, type: string}, events: list<string>}>
     */
    public static function forProp(Prop $prop): array
    {
        $listeners = [];
        foreach ($prop->live as $binding) {
            foreach ($binding['events'] as $event) {
                [$name, $channels] = self::resolve($event, $binding['channels']);
                foreach ($channels as $channel) {
                    if (is_string($channel)) {
                        $channel = new LiveChannel($channel);
                    }
                    $key = "$channel->type:$channel->name";
                    $listeners[$key] ??= [
                        'channel' => ['name' => $channel->name, 'type' => $channel->type],
                        'events' => [],
                    ];
                    if (!in_array($name, $listeners[$key]['events'], true)) {
                        $listeners[$key]['events'][] = $name;
                    }
                }
            }
        }

        return array_values($listeners);
    }

    /**
     * @param list<string|LiveChannel> $channels
     * @return array{string, list<string|LiveChannel>}
     */
    private static function resolve(string|object $event, array $channels): array
    {
        if (is_string($event) && class_exists($event) && ($channels === [] || method_exists($event, 'broadcastAs'))) {
            // A fixed broadcast name and channels need no event payload.
            try {
                $instance = (new ReflectionClass($event))->newInstanceWithoutConstructor();
                return self::fromEvent($instance, $channels);
            } catch (Throwable $e) {
                throw new LogicException("Cannot resolve $event without its payload. Pass an event instance.", 0, $e);
            }
        }

        if (is_object($event)) {
            return self::fromEvent($event, $channels);
        }
        if (trim($event) === '' || $channels === []) {
            throw new LogicException('A literal live event needs both an event name and a channel');
        }

        return [$event, $channels];
    }

    /**
     * @param list<string|LiveChannel> $channels
     * @return array{string, list<string|LiveChannel>}
     */
    private static function fromEvent(object $event, array $channels): array
    {
        $name = method_exists($event, 'broadcastAs') ? $event->broadcastAs() : $event::class;
        if ($name instanceof UnitEnum) {
            $name = $name instanceof BackedEnum ? (string) $name->value : $name->name;
        }
        if (!is_string($name) || trim($name) === '') {
            throw new LogicException('A live event must have a non-empty broadcast name');
        }

        if ($channels === []) {
            if (!method_exists($event, 'broadcastOn')) {
                throw new LogicException('Provide a channel or an event with a broadcastOn() method');
            }

            $result = $event->broadcastOn();
            foreach (is_array($result) ? $result : [$result] as $channel) {
                if (!is_string($channel) && !$channel instanceof LiveChannel) {
                    throw new LogicException('A live channel must be a string or a LiveChannel');
                }
                $channels[] = $channel;
            }
            if ($channels === []) {
                throw new LogicException('A live event must broadcast on at least one channel');
            }
        }

        return [$name, $channels];
    }
}
