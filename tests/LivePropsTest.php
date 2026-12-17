<?php

declare(strict_types=1);

namespace Solo\Inertia\Tests;

use Closure;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Solo\Inertia\Header;
use Solo\Inertia\Inertia;
use Solo\Inertia\LiveChannel;
use Solo\Inertia\Prop;
use Solo\Inertia\ScrollMetadata;
use Solo\Inertia\Tests\Fixtures\Page;

final class LivePropsTest extends TestCase
{
    private const array LISTENER = [
        'channel' => ['name' => 'orders.1', 'type' => 'private'],
        'events' => ['order.updated'],
    ];

    public function testEventProvidesItsChannelsAndName(): void
    {
        $page = self::pageOf(self::xhr(), 'Orders', [
            'order' => Inertia::live(fn() => ['id' => 1], on: new OrderUpdated(1), throttle: 5000),
        ]);

        self::assertSame(['id' => 1], self::props($page)['order']);
        self::assertSame(['order' => ['listeners' => [self::LISTENER], 'throttle' => 5000]], $page['liveProps']);
        self::assertSame('X-Socket-Id', Header::SOCKET_ID);
    }

    public function testChannelsGroupDistinctEventsAndPreserveTypesAndOrder(): void
    {
        $first = Inertia::live('time', on: ['created', 'paid', 'paid'], channel: [
            'orders', new LiveChannel('orders', 'private'), 'orders',
        ], throttle: 45);
        $second = $first->live('sent', ['orders', new LiveChannel('orders', 'presence')], throttle: 0)
            ->live('secret', new LiveChannel('orders', 'encrypted-private'));

        $page = self::pageOf(self::xhr(), 'Orders', ['events' => $second]);

        self::assertSame('time', self::props($page)['events']);
        self::assertCount(1, $first->live);
        self::assertSame(45, $first->throttle);
        self::assertSame(['events' => [
            'listeners' => [
                ['channel' => ['name' => 'orders', 'type' => 'public'], 'events' => ['created', 'paid', 'sent']],
                ['channel' => ['name' => 'orders', 'type' => 'private'], 'events' => ['created', 'paid']],
                ['channel' => ['name' => 'orders', 'type' => 'presence'], 'events' => ['sent']],
                ['channel' => ['name' => 'orders', 'type' => 'encrypted-private'], 'events' => ['secret']],
            ],
            'throttle' => 0,
        ]], $page['liveProps']);
    }

    public function testAnExplicitChannelOnlyOverridesItsOwnEvents(): void
    {
        $event = new class {
            public function broadcastOn(): string
            {
                return 'private-literal';
            }
        };
        $page = self::pageOf(self::xhr(), 'Orders', [
            'order' => Inertia::live(1, on: OrderUpdated::class, channel: 'all')
                ->live([new OrderUpdated(1), $event, FixedEvent::class]),
        ]);

        self::assertSame(['order' => ['listeners' => [
            ['channel' => ['name' => 'all', 'type' => 'public'], 'events' => ['order.updated']],
            self::LISTENER,
            ['channel' => ['name' => 'private-literal', 'type' => 'public'], 'events' => [$event::class]],
            ['channel' => ['name' => 'users', 'type' => 'public'], 'events' => ['Users/Index']],
        ]]], $page['liveProps']);
    }

    public function testSubscriptionsSurviveSkippedValuesAndRefreshOnPartialReloads(): void
    {
        $never = fn() => throw new RuntimeException('Unexpected resolution');
        $event = new OrderUpdated(1);
        $props = [
            'later' => Inertia::defer($never)->live($event),
            'extra' => Inertia::optional($never)->live($event),
            'cached' => Inertia::live($never, $event)->once(),
            'order.owner' => fn() => Inertia::live('Ada', $event),
        ];
        $request = self::xhr(headers: [Header::EXCEPT_ONCE_PROPS => 'cached']);
        $page = self::pageOf($request, 'Orders', $props);
        $entry = ['listeners' => [self::LISTENER]];

        self::assertSame(['errors' => [], 'order' => ['owner' => 'Ada']], $page['props']);
        self::assertSame(['default' => ['later']], $page['deferredProps']);
        self::assertSame(array_fill_keys(['later', 'extra', 'cached', 'order.owner'], $entry), $page['liveProps']);

        $reload = self::pageOf(self::reload('Orders', ['order.owner']), 'Orders', $props);
        self::assertSame(['order.owner' => $entry], $reload['liveProps']);
    }

    public function testAlwaysPropsAndWholeValuesKeepTheirListeners(): void
    {
        $live = Inertia::live(1, new OrderUpdated(1));
        $page = self::pageOf(self::reload('Orders', ['stats.count'], ['flags', 'auth']), 'Orders', [
            'flags' => Inertia::always([])->live(new OrderUpdated(1)),
            'auth' => Inertia::always(['count' => $live]),
            'stats' => fn() => ['count' => 2, 'total' => $live],
            'unrequested' => Inertia::live(1, OrderUpdated::class),
        ]);

        $entry = ['listeners' => [self::LISTENER]];
        self::assertSame(array_fill_keys(['flags', 'auth.count', 'stats.total'], $entry), $page['liveProps']);
    }

    public function testNumericPathsAreObjectKeysAndEventsCanUseSeveralChannels(): void
    {
        $event = new class {
            /** @return list<string|LiveChannel> */
            public function broadcastOn(): array
            {
                return ['orders', new LiveChannel('orders.1', 'private')];
            }

            public function broadcastAs(): string
            {
                return 'order.updated';
            }
        };
        $response = self::inertia()->render(self::xhr(), self::response(), 'Orders', [Inertia::live(1, $event)]);

        self::assertStringContainsString('"liveProps":{"0":', (string) $response->getBody());
        self::assertSame([['listeners' => [
            ['channel' => ['name' => 'orders', 'type' => 'public'], 'events' => ['order.updated']],
            self::LISTENER,
        ]]], self::page($response)['liveProps']);
    }

    public function testRescuedPropOmitsListenersFromTheFailedReload(): void
    {
        $props = ['order' => Inertia::defer(fn() => throw new RuntimeException(), rescue: true)
            ->live(new OrderUpdated(1))];

        self::assertArrayHasKey('liveProps', self::pageOf(self::xhr(), 'Orders', $props));
        $page = self::pageOf(self::reload('Orders', ['order']), 'Orders', $props);
        self::assertArrayNotHasKey('liveProps', $page);
        self::assertSame(['order'], $page['rescuedProps']);
    }

    public function testBroadcastValuesKeepDottedKeysAndResolveNestedValues(): void
    {
        $data = Inertia::broadcastProps([
            'order.total' => fn() => 10,
            'users' => new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return [fn() => 'Ada'];
                }
            },
        ]);

        self::assertSame(['__inertia' => ['props' => ['order.total' => 10, 'users' => ['Ada']]]], $data);
    }

    public function testPageRulesAreNotBroadcast(): void
    {
        $this->expectException(LogicException::class);
        Inertia::broadcastProps(['order' => fn() => Inertia::optional(fn() => 'ignored')]);
    }

    /** @return iterable<string, array{Closure(): Prop}> */
    public static function invalidLiveProps(): iterable
    {
        yield 'missing channels' => [fn() => Inertia::live(1, 'changed')];
        yield 'missing events' => [fn() => Inertia::live(1, [], 'orders')];
        yield 'payload-dependent class' => [fn() => Inertia::live(1, OrderUpdated::class)];
        yield 'negative throttle' => [fn() => Inertia::live(1, 'updated', 'orders', -1)];
        yield 'merge first' => [fn() => Inertia::merge([])->live('updated', 'orders')];
        yield 'live first' => [fn() => Inertia::live([], 'updated', 'orders')->deepMerge()];
        yield 'scroll' => [fn() => Inertia::scroll([], new ScrollMetadata())->live('updated', 'orders')];
    }

    #[DataProvider('invalidLiveProps')]
    public function testInvalidCombinationsAreRejected(Closure $make): void
    {
        $this->expectException(LogicException::class);
        self::pageOf(self::xhr(), 'Orders', ['order' => $make()]);
    }

    public function testUnknownChannelTypeFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LiveChannel('orders', 'unknown');
    }
}

final readonly class OrderUpdated
{
    public function __construct(private int $id)
    {
    }

    public function broadcastOn(): LiveChannel
    {
        return new LiveChannel("orders.$this->id", 'private');
    }

    public function broadcastAs(): string
    {
        return 'order.updated';
    }
}

final class FixedEvent
{
    public function __construct()
    {
        throw new RuntimeException('A class name must not invoke its constructor');
    }

    public function broadcastOn(): string
    {
        return 'users';
    }

    public function broadcastAs(): Page
    {
        return Page::UsersIndex;
    }
}
