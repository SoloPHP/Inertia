<?php

declare(strict_types=1);

namespace Solo\Inertia\Internal;

use Closure;
use Solo\Inertia\Prop;
use Solo\Inertia\ScrollMetadata;
use UnexpectedValueException;

/**
 * Collects the protocol fields for a single page as its props are resolved.
 *
 * @internal
 */
final class PropMetadata
{
    /** @var list<string> */
    private array $sharedProps = [];
    /** @var list<string> */
    private array $mergeProps = [];
    /** @var list<string> */
    private array $prependProps = [];
    /** @var list<string> */
    private array $deepMergeProps = [];
    /** @var list<string> */
    private array $matchPropsOn = [];
    /** @var array<string, list<string>> */
    private array $deferredProps = [];
    /** @var list<string> */
    private array $rescued = [];
    /** @var array<string, array<string, mixed>> */
    private array $scrollProps = [];
    /** @var array<string, array{prop: string, expiresAt: int|null}> */
    private array $onceProps = [];
    /** @var array<string, array<string, mixed>> */
    private array $liveProps = [];

    /** @param array<array-key, mixed> $shared */
    public function __construct(private readonly PropFilter $filter, array $shared)
    {
        foreach (array_keys($shared) as $key) {
            $this->sharedProps[] = explode('.', (string) $key, 2)[0];
        }
        $this->sharedProps = array_values(array_unique($this->sharedProps));
    }

    /** Deferred and optional props can carry labels before they have a value. */
    public function skipped(Prop $prop, string $path, bool $loaded): void
    {
        // The client subscribes even before a deferred or optional value arrives.
        if ($prop->live !== []) {
            $this->collectLive($prop, $path);
        }
        if ($prop->group !== null && !$loaded) {
            $this->deferredProps[$prop->group][] = $path;
        }
        if ($prop->optional || $prop->group !== null) {
            $this->collectMerge($prop, $path);
        }
        $this->collectOnce($prop, $path);
    }

    public function rescued(string $path): void
    {
        $this->rescued[] = $path;
    }

    public function resolved(Prop $prop, string $path, mixed $value, bool $whole): void
    {
        $this->collectMerge($prop, $path);
        if ($prop->scroll !== null) {
            $this->collectScroll($prop, $path, $value);
        }
        $this->collectOnce($prop, $path);
        if ($prop->live !== [] && ($whole || $prop->always || $this->filter->selects($path))) {
            $this->collectLive($prop, $path);
        }
    }

    private function collectLive(Prop $prop, string $path): void
    {
        $this->liveProps[$path] = ['listeners' => LiveListeners::forProp($prop)];
        if ($prop->throttle !== null) {
            $this->liveProps[$path]['throttle'] = $prop->throttle;
        }
    }

    private function collectMerge(Prop $prop, string $path): void
    {
        if ($prop->merge === null && $prop->scroll === null) {
            return;
        }
        // A reset prop is sent unlabeled, so the client replaces it
        if ($this->filter->resets($path) || !$this->filter->selects($path)) {
            return;
        }

        if ($prop->scroll !== null) {
            if ($this->filter->prependScroll) {
                $this->prependProps[] = "$path.$prop->wrapper";
            } else {
                $this->mergeProps[] = "$path.$prop->wrapper";
            }
        } elseif ($prop->merge === 'deep') {
            $this->deepMergeProps[] = $path;
        } elseif ($prop->appendAt === [] && $prop->prependAt === []) {
            if ($prop->merge === 'append') {
                $this->mergeProps[] = $path;
            } else {
                $this->prependProps[] = $path;
            }
        } else {
            foreach ($prop->appendAt as $at) {
                $this->mergeProps[] = "$path.$at";
            }
            foreach ($prop->prependAt as $at) {
                $this->prependProps[] = "$path.$at";
            }
        }

        foreach ($prop->matchOn as $field) {
            $this->matchPropsOn[] = "$path.$field";
        }
    }

    private function collectScroll(Prop $prop, string $path, mixed $value): void
    {
        $metadata = $prop->scroll instanceof Closure ? ($prop->scroll)($value) : $prop->scroll;
        if (!$metadata instanceof ScrollMetadata) {
            throw new UnexpectedValueException(sprintf(
                'The scroll metadata of prop %s must be a %s, %s returned',
                $path,
                ScrollMetadata::class,
                get_debug_type($metadata),
            ));
        }

        $this->scrollProps[$path] = $metadata->toArray() + ['reset' => $this->filter->resets($path)];
    }

    private function collectOnce(Prop $prop, string $path): void
    {
        if (!$prop->once || !$this->filter->selects($path)) {
            return;
        }

        $this->onceProps[$prop->key ?? $path] = ['prop' => $path, 'expiresAt' => $prop->expiresAt];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $metadata = array_filter([
            'sharedProps' => $this->sharedProps,
            'mergeProps' => $this->mergeProps,
            'prependProps' => $this->prependProps,
            'deepMergeProps' => $this->deepMergeProps,
            'matchPropsOn' => $this->matchPropsOn,
            'deferredProps' => $this->deferredProps,
            'rescuedProps' => $this->rescued,
            'scrollProps' => $this->scrollProps,
            'onceProps' => $this->onceProps,
            'liveProps' => $this->liveProps,
        ], static fn(array $value): bool => $value !== []);

        // Keyed by group, path or once key: objects in JSON even for a key such as "0"
        foreach (['deferredProps', 'scrollProps', 'onceProps', 'liveProps'] as $name) {
            if (isset($metadata[$name])) {
                $metadata[$name] = (object) $metadata[$name];
            }
        }

        return $metadata;
    }
}
