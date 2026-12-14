<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Http\ApiKeysMatchedToClientIds;

use PHPUnit\Framework\TestCase;

final class InMemoryApiKeysMatchedToClientIdsTest extends TestCase
{
    /**
     * @test
     * @dataProvider matchingApiKeysProvider
     */
    public function it_matches_api_keys_case_insensitively(string $configuredApiKey, string $requestedApiKey): void
    {
        $apiKeysMatchedToClientIds = new InMemoryApiKeysMatchedToClientIds([
            $configuredApiKey => 'My_Client_ID',
        ]);

        $this->assertSame('My_Client_ID', $apiKeysMatchedToClientIds->getClientId($requestedApiKey));
    }

    public function matchingApiKeysProvider(): array
    {
        return [
            'identical' => ['c8a2f0d4-3b1e-4f6a-9d7c-1e2b3a4c5d6e', 'c8a2f0d4-3b1e-4f6a-9d7c-1e2b3a4c5d6e'],
            'uppercase request' => ['c8a2f0d4-3b1e-4f6a-9d7c-1e2b3a4c5d6e', 'C8A2F0D4-3B1E-4F6A-9D7C-1E2B3A4C5D6E'],
            'uppercase config' => ['C8A2F0D4-3B1E-4F6A-9D7C-1E2B3A4C5D6E', 'c8a2f0d4-3b1e-4f6a-9d7c-1e2b3a4c5d6e'],
            'mixed case on both sides' => ['c8A2f0D4-3b1E-4f6A-9d7C-1e2B3a4C5d6E', 'C8a2F0d4-3B1e-4F6a-9D7c-1E2b3A4c5D6e'],
        ];
    }

    /**
     * @test
     */
    public function it_throws_for_an_unknown_api_key_and_keeps_its_original_case(): void
    {
        $apiKeysMatchedToClientIds = new InMemoryApiKeysMatchedToClientIds([
            'c8a2f0d4-3b1e-4f6a-9d7c-1e2b3a4c5d6e' => 'My_Client_ID',
        ]);

        $this->expectExceptionObject(new UnmatchedApiKey('UNKNOWN-Api-Key'));

        $apiKeysMatchedToClientIds->getClientId('UNKNOWN-Api-Key');
    }
}
