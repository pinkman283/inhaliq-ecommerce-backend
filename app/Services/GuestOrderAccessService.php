<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderAccessToken;

/**
 * Issues, verifies, and revokes cryptographically random, hashed guest order/invoice access tokens.
 */
class GuestOrderAccessService
{
    public const DEFAULT_TTL_DAYS = 30;

    /**
     * Issue a new cryptographically random token for the given order, persisting only its SHA-256 hash.
     *
     * @return array{token: OrderAccessToken, raw_token: string}
     */
    public function issueTokenForOrder(
        Order $order,
        string $scope = OrderAccessToken::SCOPE_ORDER_AND_INVOICE,
        ?int $ttlDays = null
    ): array {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $days = max(1, $ttlDays ?? self::DEFAULT_TTL_DAYS);

        $token = OrderAccessToken::create([
            'order_id' => $order->id,
            'token_hash' => $tokenHash,
            'scope' => $scope,
            'expires_at' => now()->addDays($days),
        ]);

        return [
            'token' => $token,
            'raw_token' => $rawToken,
        ];
    }

    /**
     * Verify a raw guest access token against the target order and required scope.
     */
    public function verifyToken(Order $order, ?string $rawToken, string $requiredScope): ?OrderAccessToken
    {
        $candidate = trim((string) $rawToken);
        if ($candidate === '' || strlen($candidate) < 32 || !ctype_xdigit($candidate)) {
            return null;
        }

        $tokenHash = hash('sha256', $candidate);

        $record = OrderAccessToken::where('order_id', $order->id)
            ->where('token_hash', $tokenHash)
            ->first();

        if (!$record || !$record->isValidForScope($requiredScope)) {
            return null;
        }

        $record->forceFill(['last_used_at' => now()])->saveQuietly();

        return $record;
    }

    /**
     * Revoke all active guest tokens for an order (e.g., deletion, compromise, or rotation).
     */
    public function revokeAllForOrder(Order $order): int
    {
        return OrderAccessToken::where('order_id', $order->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
