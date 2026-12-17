<?php

namespace App\Services\Payments;

/**
 * Verifies Nomod webhook signatures (Svix scheme), per
 * https://nomod.com/docs/webhooks/verifying-webhook-signatures
 *
 * signed content = svix-id . "." . svix-timestamp . "." . rawBody
 * key            = base64_decode(secret without "whsec_")
 * header         = space-separated list of "v1,<base64 HMAC-SHA256>"
 */
class NomodWebhookVerifier
{
    public function verify(string $rawBody, ?string $id, ?string $timestamp, ?string $signatureHeader, ?int $now = null): bool
    {
        $secret = (string) config('payments.nomod.webhook_secret');
        if ($secret === '' || !$id || !$timestamp || !$signatureHeader || !ctype_digit($timestamp)) {
            return false;
        }

        $now ??= time();
        if (abs($now - (int) $timestamp) > (int) config('payments.nomod.webhook_tolerance', 300)) {
            return false; // replay protection
        }

        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false) {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$rawBody}", $key, true));

        foreach (explode(' ', $signatureHeader) as $part) {
            [$version, $sig] = array_pad(explode(',', $part, 2), 2, null);
            if ($version === 'v1' && $sig !== null && hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }
}
