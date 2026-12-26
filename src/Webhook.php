<?php

namespace MalipoOne;

class Webhook
{
    /**
     * Check that a webhook delivery was signed with your endpoint's secret.
     *
     * @param  string $payload    The raw request body, exactly as received.
     * @param  string $signature  The X-Malipo-Signature header: `t=<unix>,v1=<hmac>`.
     * @param  string $secret     Your endpoint's signing secret (`whsec_...`).
     * @param  int    $tolerance  Maximum age in seconds, to block replays. 0 disables the check.
     */
    public static function verify(string $payload, string $signature, string $secret, int $tolerance = 300): bool
    {
        if ($secret === '' || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $signature, $parts)) {
            return false;
        }

        [, $timestamp, $hmac] = $parts;

        if ($tolerance > 0 && abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp . '.' . $payload, $secret), $hmac);
    }
}
