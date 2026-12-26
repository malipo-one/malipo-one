<?php

namespace MalipoOne;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use MalipoOne\Exceptions\AuthenticationException;
use MalipoOne\Exceptions\MalipoOneException;
use MalipoOne\Exceptions\ValidationException;
use MalipoOne\Resources\Balance;
use MalipoOne\Resources\PaymentLink;
use MalipoOne\Resources\Payment;
use MalipoOne\Resources\Refund;

class Client
{
    public const VERSION = '1.1.1';

    private const DEFAULT_BASE_URL = 'https://malipo.one';
    private const TOKEN_PATH       = '/oauth/token';
    private const API_PREFIX       = '/api/v1';

    private HttpClient $http;
    private ?string $accessToken  = null;
    private int $tokenExpiresAt   = 0;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL
    ) {
        $this->http = new HttpClient([
            'timeout'  => 30,
            'headers'  => [
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
                'User-Agent'   => 'MalipoOne-PHP-SDK/' . self::VERSION,
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Resource accessors
    // -------------------------------------------------------------------------

    public function paymentLinks(): PaymentLink
    {
        return new PaymentLink($this);
    }

    public function payments(): Payment
    {
        return new Payment($this);
    }

    public function refunds(): Refund
    {
        return new Refund($this);
    }

    public function balance(): Balance
    {
        return new Balance($this);
    }

    // -------------------------------------------------------------------------
    // HTTP helpers (used by resource classes)
    // -------------------------------------------------------------------------

    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, ['query' => $query]);
    }

    public function post(string $path, array $body = [], array $headers = []): array
    {
        return $this->request('POST', $path, ['json' => $body, 'headers' => $headers]);
    }

    // -------------------------------------------------------------------------
    // Token management
    // -------------------------------------------------------------------------

    private function token(): string
    {
        if ($this->accessToken && time() < $this->tokenExpiresAt - 60) {
            return $this->accessToken;
        }

        try {
            $response = $this->http->post($this->url(self::TOKEN_PATH), [
                'json' => [
                    'grant_type'    => 'client_credentials',
                    'client_id'     => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope'         => '',
                ],
            ]);
        } catch (GuzzleException $e) {
            throw $this->exceptionFor($e, tokenRequest: true);
        }

        $data = json_decode((string) $response->getBody(), true);

        $this->accessToken    = $data['access_token'];
        $this->tokenExpiresAt = time() + ($data['expires_in'] ?? 86400);

        return $this->accessToken;
    }

    private function request(string $method, string $path, array $options = []): array
    {
        $options['headers'] = array_merge(
            $options['headers'] ?? [],
            ['Authorization' => 'Bearer ' . $this->token()]
        );

        try {
            $response = $this->http->request($method, $this->url(self::API_PREFIX . $path), $options);
        } catch (GuzzleException $e) {
            throw $this->exceptionFor($e);
        }

        return json_decode((string) $response->getBody(), true);
    }

    /** Appends the path to the base URL, keeping any sub-folder the base URL has. */
    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/') . $path;
    }

    private function exceptionFor(GuzzleException $e, bool $tokenRequest = false): MalipoOneException
    {
        if (! $e instanceof BadResponseException) {
            return new MalipoOneException('Could not complete the request to Malipo One.', 0, [], $e);
        }

        $response   = $e->getResponse();
        $status     = $response->getStatusCode();
        $body       = json_decode((string) $response->getBody(), true);
        $body       = is_array($body) ? $body : [];
        $message    = $body['message'] ?? null;
        $retryAfter = $response->hasHeader('Retry-After') ? (int) $response->getHeaderLine('Retry-After') : null;

        // The token endpoint answers 400/401 in OAuth 2.0 format when the credentials are wrong.
        // Anything else there (IP allowlist, rate limit, outage) is reported as what it is.
        if ($status === 401 || ($tokenRequest && $status === 400)) {
            $this->accessToken = null;
            $message = $tokenRequest ? 'Invalid client credentials.' : ($message ?? 'Unauthenticated.');

            return new AuthenticationException($message, $status, $body, $e, $retryAfter);
        }

        if ($status === 422) {
            return new ValidationException($message ?? 'Validation failed.', $status, $body, $e, $retryAfter);
        }

        $message ??= $status >= 500 ? 'Malipo One server error. Try again later.' : 'API error.';

        return new MalipoOneException($message, $status, $body, $e, $retryAfter);
    }
}
