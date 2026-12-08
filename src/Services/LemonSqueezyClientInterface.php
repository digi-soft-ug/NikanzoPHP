<?php

declare(strict_types=1);

namespace Nikanzo\Services;

/**
 * Interface for LemonSqueezyClient to allow mocking in tests.
 */
interface LemonSqueezyClientInterface
{
    /**
     * Create a hosted checkout session.
     */
    public function createCheckout(string $variantId, int $userId, string $userEmail, string $successUrl): string;

    /**
     * Verify incoming webhook signatures.
     */
    public function verifyWebhookSignature(string $payload, string $signature, ?string $secret = null): bool;

    // Add other public methods as needed
}
