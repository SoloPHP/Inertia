<?php

declare(strict_types=1);

namespace Solo\Inertia\Internal;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final class Redirect
{
    public static function isRedirect(int $status): bool
    {
        return in_array($status, [301, 302, 303, 307, 308], true);
    }

    public static function to(ResponseInterface $response, string $url, int $status = 302): ResponseInterface
    {
        if (!self::isRedirect($status)) {
            throw new InvalidArgumentException("A redirect has the status 301, 302, 303, 307 or 308, $status given");
        }

        return $response->withStatus($status)->withHeader('Location', $url);
    }
}
