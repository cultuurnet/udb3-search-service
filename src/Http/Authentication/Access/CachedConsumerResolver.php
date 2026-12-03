<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Http\Authentication\Access;

use Psr\Cache\InvalidArgumentException;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * An API key comes straight from the request and may hold characters the cache refuses in a key.
 * Such a key skips the cache and goes to the decoratee, which decides whether it is valid.
 */
final class CachedConsumerResolver implements ConsumerResolver
{
    private CacheInterface $cache;

    private ConsumerResolver $consumerResolver;

    public function __construct(
        CacheInterface $cache,
        ConsumerResolver $consumerResolver
    ) {
        $this->cache = $cache;
        $this->consumerResolver = $consumerResolver;
    }

    public function getStatus(string $apiKey): string
    {
        try {
            return $this->cache->get(
                $this->createCacheKey($apiKey, 'status'),
                function () use ($apiKey) {
                    return $this->consumerResolver->getStatus($apiKey);
                }
            );
        } catch (InvalidArgumentException) {
            return $this->consumerResolver->getStatus($apiKey);
        }
    }

    public function getDefaultQuery(string $apiKey): ?string
    {
        try {
            return $this->cache->get(
                $this->createCacheKey($apiKey, 'query'),
                function () use ($apiKey) {
                    return $this->consumerResolver->getDefaultQuery($apiKey);
                }
            );
        } catch (InvalidArgumentException) {
            return $this->consumerResolver->getDefaultQuery($apiKey);
        }
    }

    private function createCacheKey(string $apiKey, string $property): string
    {
        return 'consumer_id_' . $apiKey . '_' . $property;
    }
}
