<?php

namespace MalipoOne\Resources;

use MalipoOne\Client;

class Payment
{
    public function __construct(private readonly Client $client) {}

    /**
     * List payments, newest first. Returns `data` and `meta`. Each item has
     * `id`, `status` and `phone`; the `uuid`, `result` and `msisdn` fields are
     * deprecated.
     *
     * @param  array{status?: 'PENDING'|'SUCCESS'|'FAILED', per_page?: int, page?: int} $filters
     */
    public function list(array $filters = []): array
    {
        return $this->client->get('/payments', $filters);
    }

    /**
     * Retrieve a single payment by its Malipo UUID.
     */
    public function get(string $uuid): array
    {
        return $this->client->get("/payments/{$uuid}");
    }

    /**
     * Initiate a mobile-money USSD push to a customer's phone. The payment is
     * queued and returned with `status: pending`.
     *
     * Direct collection is being rolled out: until it is enabled the API answers
     * 503 with the error code `not_available`. Use payment links meanwhile.
     *
     * Requires a unique Idempotency-Key header per attempt.
     *
     * CRDB has no USSD-push rail — a customer can't approve a CRDB payment
     * this way. Use paymentLinks()->create() for CRDB instead: it gives you
     * a hosted page showing the reference to pay against on any CRDB
     * channel, and settles via callback once CRDB confirms it.
     *
     * @param  array{
     *     amount: float|int,
     *     currency: string,
     *     phone: string,
     *     reference: string,
     *     operator: 'MPESA'|'TIGOPESA'|'HALOPESA'|'AIRTEL'|'CRDB',
     *     description?: string,
     * } $params
     * @param  string $idempotencyKey  A unique UUID v4 per payment attempt.
     */
    public function initiate(array $params, string $idempotencyKey): array
    {
        return $this->client->post('/payments', $params, [
            'Idempotency-Key' => $idempotencyKey,
        ]);
    }
}
