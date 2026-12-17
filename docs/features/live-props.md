# Live Props

With [Inertia client 3.11+](https://github.com/inertiajs/inertia/releases/tag/v3.11.0), a page can listen for broadcast events and refresh just the props they affect. The PHP adapter describes the subscriptions in `liveProps`. Your application publishes the events and authorizes access to channels.

## Subscribe to an event

```php
use Solo\Inertia\Inertia;
use Solo\Inertia\LiveChannel;

return $inertia->render($request, $response, 'Orders/Show', [
    'status' => Inertia::live(
        fn() => $orders->status($id),
        on: ['order.updated', 'order.cancelled'],
        channel: new LiveChannel("orders.$id", 'private'),
        throttle: 500,
    ),
]);
```

When either event arrives, the client requests `status` with a [partial reload](/features/partial-reloads). The optional `throttle` sets the interval between refreshes in milliseconds for this prop. Omit it to inherit the client's setting. Zero disables throttling.

Pass one channel or a list. A string always denotes a public channel. For other types, use a [LiveChannel](/api/prop#livechannel) with an unprefixed name. The transport handles the prefix.

## Use event objects

An event can supply its own channels and name. No framework interface is required.

```php
final readonly class OrderUpdated
{
    public function __construct(private int $orderId) {}

    public function broadcastOn(): LiveChannel
    {
        return new LiveChannel("orders.$this->orderId", 'private');
    }

    public function broadcastAs(): string
    {
        return 'order.updated';
    }
}

$event = new OrderUpdated($id);
$metrics = Inertia::defer(fn() => $orders->metrics($id))->live(on: $event);
```

- `broadcastOn()` may return a string, a `LiveChannel`, or an array of them. An explicit `channel:` overrides it for that call.
- Without `broadcastAs()`, the event name is its fully qualified class name. Use a class name as `on:` only for fixed methods that work without a constructor or payload.
- An array of events keeps each event's own channels. Calling `->live()` again adds listeners. Repeated event and channel pairs subscribe once.
- Combine live updates with `always()`, `defer()`, `optional()` and `once()`. The client waits until an optional prop is requested before refreshing it. Combining live updates with merge or infinite scroll throws `LogicException`.

## Configure the client

Pass a transport to your existing `createInertiaApp()` call. For example, with a configured Pusher client and the Svelte adapter:

```js
import { createInertiaApp } from '@inertiajs/svelte'
import { pusher } from '@inertiajs/core/pusher'

createInertiaApp({
    // Keep your existing page resolver and setup.
    live: pusher({ client }),
})
```

The [official live props guide](https://laravel.com/inertia/docs/live-props) also covers Echo, Action Cable and custom transports. If your broadcaster supports excluding the sending connection, read its ID with `$request->getHeaderLine(Header::SOCKET_ID)` using `Solo\Inertia\Header`. An absent header returns an empty string.

## Sending values

To update the page without a reload, include values in the event payload sent by your broadcaster.

```php
$payload = [
    'orderId' => (string) $id,
    ...Inertia::broadcastProps(['status' => fn() => $order->status]),
];
// ['orderId' => '42', '__inertia' => ['props' => ['status' => 'shipped']]]
```

Use the exact prop path as the key, including dots for nested props. The helper resolves closures and JSON-serializable values. Page rules such as `Inertia::optional()` are invalid in a broadcast. Only listening props use the values. If the event omits a listening prop, the client requests it as usual.

Only include data that every subscriber may see. For user-specific data or [BigInt conversion](/features/big-integers), omit the value and let the page request resolve it.
