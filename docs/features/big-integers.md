# Big Integers

JavaScript numbers can lose precision when an ID exceeds `9_007_199_254_740_991`. With [Inertia client 3.8+](https://github.com/inertiajs/inertia/releases/tag/v3.8.0), enable `preserveBigIntegers` to receive exact values as native JavaScript `bigint`. The setting defaults to `false`.

## Enable globally or for one response

```php
use Solo\Inertia\Inertia;

$inertia = new Inertia($rootView, preserveBigIntegers: true);

return $inertia->render($request, $response, 'Orders/Show', [
    'order' => ['id' => 900719925474099988],
]);
```

An individual `render()` call can enable or disable the feature. Omitting the argument or passing `null` keeps the service setting.

```php
return $inertia->render(
    $request,
    $response,
    'Orders/Show',
    props: ['order' => $order],
    preserveBigIntegers: true,
);
```

## What the client receives

The page contains `"preserveBigIntegers": true`. The adapter wraps PHP integers outside the inclusive range from `-9007199254740991` to `9007199254740991` as markers.

```json
{"order":{"id":{"$bigint":"900719925474099988"}}}
```

The Inertia client restores the ID to `900719925474099988n`. Smaller integers remain numbers, so code displaying an ID can use `String(order.id)` with either type. Strings of digits and floats keep their original types. For values outside PHP's integer range, use a decimal string from the start.

The adapter processes resolved props and flash data for HTML, JSON, partial reloads and SSR. It handles nested arrays, public object properties, backed enums and `JsonSerializable` values. Built-in objects such as `DateTime` keep their usual serialization. Template-only view data stays untouched.

On enabled pages, reserve the `$bigint` key for markers. If a page uses that key in its own data, disable conversion for that page. For form submissions, see the [official guide](https://laravel.com/inertia/docs/big-integers).
