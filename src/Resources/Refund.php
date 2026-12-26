<?php

namespace MalipoOne\Resources;

use MalipoOne\Client;

class Refund
{
    public function __construct(private readonly Client $client) {}

    /**
     * Issue a full or partial refund on a successful payment.
     * Omit `amount` to refund whatever has not been refunded yet.
     *
     * Until refunds are enabled the API answers 503 with the error code
     * `not_available`. Processing is asynchronous: listen for the
     * `refund.processed` webhook and check its `status`.
     *
     * Requires a unique Idempotency-Key header per attempt.
     *
     * @param  array{
     *     payment_id: string,
     *     reason: string,
     *     amount?: float|int,
     * } $params
     * @param  string $idempotencyKey  A unique UUID v4 per refund attempt.
     */
    public function create(array $params, string $idempotencyKey): array
    {
        return $this->client->post('/refunds', $params, [
            'Idempotency-Key' => $idempotencyKey,
        ]);
    }
}
