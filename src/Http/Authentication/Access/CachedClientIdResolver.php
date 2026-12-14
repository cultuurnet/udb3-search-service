<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Http\Authentication\Access;

use Psr\Cache\InvalidArgumentException;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * A client id comes straight from the request and may hold characters the cache refuses in a key.
 * Such a client id skips the cache and goes to the decoratee, which decides whether it is valid.
 */
final class CachedClientIdResolver implements ClientIdResolver
{
    public const SAPI_ACCESS = 'sapi_access';

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ClientIdResolver $clientIdAccess
    ) {
    }

    public function hasSapiAccess(string $clientId): bool
    {
        try {
            return $this->cache->get(
                $this->createCacheKey($clientId, self::SAPI_ACCESS),
                function () use ($clientId) {
                    return $this->clientIdAccess->hasSapiAccess($clientId);
                }
            );
        } catch (InvalidArgumentException) {
            return $this->clientIdAccess->hasSapiAccess($clientId);
        }
    }

    private function createCacheKey(string $clientId, string $scope): string
    {
        return 'client_id_' . $clientId . '_' . $scope;
    }
}
