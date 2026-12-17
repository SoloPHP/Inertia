<?php

declare(strict_types=1);

namespace Solo\Inertia\Internal;

use Psr\Http\Message\ServerRequestInterface;
use Solo\Inertia\Header;
use Solo\Inertia\Inertia;
use Solo\Inertia\Prop;

/**
 * The selection and client state sent with one visit.
 *
 * @internal
 */
final readonly class PropFilter
{
    public bool $partial;
    public bool $prependScroll;
    /** @var list<string> */
    private array $only;
    /** @var list<string> */
    private array $except;
    /** @var list<string> */
    private array $reset;
    /** @var list<string> */
    private array $loadedOnce;

    public function __construct(ServerRequestInterface $request, string $component)
    {
        $inertia = Inertia::isInertia($request);
        $this->partial = $inertia && $request->getHeaderLine(Header::PARTIAL_COMPONENT) === $component;
        $this->only = $this->partial ? HeaderList::of($request, Header::PARTIAL_DATA) : [];
        $this->except = $this->partial ? HeaderList::of($request, Header::PARTIAL_EXCEPT) : [];
        $this->reset = $this->partial ? HeaderList::of($request, Header::RESET) : [];
        $this->prependScroll = $this->partial
            && $request->getHeaderLine(Header::INFINITE_SCROLL_MERGE_INTENT) === 'prepend';
        $this->loadedOnce = $inertia && !$this->partial ? HeaderList::of($request, Header::EXCEPT_ONCE_PROPS) : [];
    }

    /** The path is selected, or is a parent of a selected path and must be traversed */
    public function reaches(string $path): bool
    {
        return $this->matches($path, includeParents: true);
    }

    /** The path itself is selected, so it gets its merge, once and live labels */
    public function selects(string $path): bool
    {
        return $this->matches($path, includeParents: false);
    }

    private function matches(string $path, bool $includeParents): bool
    {
        if (Paths::within($path, $this->except)) {
            return false;
        }

        return $this->only === [] || Paths::within($path, $this->only, $includeParents);
    }

    /** A selected branch without exclusions needs no further filtering. */
    public function selectsWholeBranch(string $path): bool
    {
        return $this->except === [] && ($this->only === [] || in_array($path, $this->only, true));
    }

    public function resets(string $path): bool
    {
        return in_array($path, $this->reset, true);
    }

    public function clientHas(Prop $prop, string $path): bool
    {
        return $prop->once && !$prop->fresh && in_array($prop->key ?? $path, $this->loadedOnce, true);
    }
}
