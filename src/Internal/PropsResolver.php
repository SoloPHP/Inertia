<?php

declare(strict_types=1);

namespace Solo\Inertia\Internal;

use Closure;
use JsonSerializable;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Solo\Inertia\Prop;
use Throwable;

/**
 * Resolves the props of one page for one request, following the protocol's prop
 * evaluation model, and collects the metadata the client needs about them.
 *
 * A full visit resolves every prop except optional and deferred ones, and once props
 * the client already has. A partial reload of the same component resolves the props
 * it asks for by path: "auth" selects all of auth, "auth.user" only that branch.
 * Always props are resolved on both. A value resolved as a whole, such as a Closure
 * that returns an array, is sent whole.
 *
 * @internal
 */
final readonly class PropsResolver
{
    private PropFilter $filter;

    public function __construct(
        ServerRequestInterface $request,
        string $component,
        private ?LoggerInterface $logger = null,
    ) {
        $this->filter = new PropFilter($request, $component);
    }

    /**
     * @param array<array-key, mixed> $shared Props shared with every page
     * @param array<array-key, mixed> $props  The page's own props, which win over shared ones
     * @return array{array<array-key, mixed>, array<string, mixed>} The props and the page object's metadata
     */
    public function resolve(array $shared, array $props): array
    {
        $metadata = new PropMetadata($this->filter, $shared);
        $props = $this->unpackDotted(array_replace($shared, $props));
        $props = $this->resolveProps($props, $metadata, '', !$this->filter->partial);

        return [$props, $metadata->toArray()];
    }

    /**
     * Broadcasts carry values only. Dotted paths stay literal for the client's event lookup.
     *
     * @param array<array-key, mixed> $props
     * @return array<array-key, mixed>
     */
    public static function broadcast(array $props): array
    {
        $result = [];
        foreach ($props as $key => $prop) {
            $value = $prop instanceof Prop ? $prop : self::value($prop);
            if ($value instanceof Prop) {
                throw new LogicException('Broadcast values cannot use page prop rules');
            }
            $result[$key] = is_array($value) ? self::broadcast($value) : $value;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $props
     * @param bool $whole The entire branch was selected or resolved as a single value
     * @return array<array-key, mixed>
     */
    private function resolveProps(array $props, PropMetadata $metadata, string $prefix, bool $whole): array
    {
        // Copy-on-write: plain rows and lists are reused, only arrays with changes are copied.
        foreach ($props as $key => $prop) {
            if ($whole && !is_array($prop) && !is_object($prop)) {
                continue;
            }

            $path = $prefix === '' ? (string) $key : "$prefix.$key";
            if (!$whole && !($prop instanceof Prop && $prop->always) && !$this->filter->reaches($path)) {
                unset($props[$key]);
                continue;
            }

            if (is_array($prop)) {
                $all = $whole || $this->filter->selectsWholeBranch($path);
                $value = $this->resolveProps($prop, $metadata, $path, $all);
                if ($value !== $prop) {
                    $props[$key] = $value;
                }
                continue;
            }

            if (!$prop instanceof Prop && !$prop instanceof Closure && !$prop instanceof JsonSerializable) {
                continue;
            }

            if ($prop instanceof Prop && $this->skip($prop, $path, $metadata)) {
                unset($props[$key]);
                continue;
            }

            try {
                $value = self::value($prop);
                // A Closure may return a Prop with its own evaluation rules.
                if ($value instanceof Prop) {
                    $prop = $value;
                    if ($this->skip($prop, $path, $metadata)) {
                        unset($props[$key]);
                        continue;
                    }
                    $value = self::value($prop);
                }
            } catch (Throwable $e) {
                if (!$prop instanceof Prop || !$prop->rescue) {
                    throw $e;
                }

                $this->logger?->error('Deferred prop {prop} failed and was left out: {message}', [
                    'prop' => $path,
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $metadata->rescued($path);
                unset($props[$key]);
                continue;
            }

            if ($prop instanceof Prop) {
                $metadata->resolved($prop, $path, $value, $whole);
            }

            $props[$key] = is_array($value) ? $this->resolveProps($value, $metadata, $path, true) : $value;
        }

        return $props;
    }

    private function skip(Prop $prop, string $path, PropMetadata $metadata): bool
    {
        if ($this->filter->partial) {
            return false;
        }

        $loaded = $this->filter->clientHas($prop, $path);
        if (!$prop->optional && $prop->group === null && !$loaded) {
            return false;
        }

        $metadata->skipped($prop, $path, $loaded);

        return true;
    }

    private static function value(mixed $prop): mixed
    {
        $value = $prop instanceof Prop ? $prop->value : $prop;
        if ($value instanceof Closure) {
            $value = $value();
        }

        return $value instanceof JsonSerializable ? $value->jsonSerialize() : $value;
    }

    /**
     * Top-level keys with dots, such as "auth.user", become nested props. A Closure on
     * the way is resolved, so the prop can nest into what it returns.
     *
     * @param array<array-key, mixed> $props
     * @return array<array-key, mixed>
     */
    private function unpackDotted(array $props): array
    {
        foreach (array_keys($props) as $key) {
            if (!is_string($key) || !str_contains($key, '.')) {
                continue;
            }

            $value = $props[$key];
            unset($props[$key]);

            $segments = explode('.', $key);
            $leaf = array_pop($segments);
            $node = &$props;
            $path = '';
            foreach ($segments as $segment) {
                $path = $path === '' ? $segment : "$path.$segment";
                $branch = $node[$segment] ?? [];
                if ($branch instanceof Closure) {
                    if (!$this->filter->reaches($path)) {
                        continue 2;
                    }
                    $branch = $branch();
                }
                if (!is_array($branch)) {
                    throw new LogicException("Prop $key cannot be set: $path is not an array");
                }
                $node[$segment] = $branch;
                $node = &$node[$segment];
            }
            $node[$leaf] = $value;
            unset($node);
        }

        return $props;
    }
}
