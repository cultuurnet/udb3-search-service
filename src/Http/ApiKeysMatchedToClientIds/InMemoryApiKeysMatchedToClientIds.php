<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Http\ApiKeysMatchedToClientIds;

final class InMemoryApiKeysMatchedToClientIds implements ApiKeysMatchedToClientIds
{
    /**
     * @var array<string, string>
     */
    private readonly array $apiKeysMatchedToClientIds;

    /**
     * @param array<string, string> $apiKeysMatchedToClientIds
     */
    public function __construct(array $apiKeysMatchedToClientIds)
    {
        // Legacy integrations send their API key in whatever case it was handed out in, so matching must
        // ignore case to stay backwards compatible.
        $this->apiKeysMatchedToClientIds = array_change_key_case($apiKeysMatchedToClientIds, CASE_LOWER);
    }

    public function getClientId(string $apiKey): string
    {
        $normalizedApiKey = strtolower($apiKey);
        if (!array_key_exists($normalizedApiKey, $this->apiKeysMatchedToClientIds)) {
            throw new UnmatchedApiKey($apiKey);
        }
        return $this->apiKeysMatchedToClientIds[$normalizedApiKey];
    }
}
