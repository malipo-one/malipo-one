<?php

namespace MalipoOne\Tests;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MalipoOne\Client;
use MalipoOne\Exceptions\AuthenticationException;
use MalipoOne\Exceptions\MalipoOneException;
use MalipoOne\Exceptions\ValidationException;
use MalipoOne\Webhook;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    private function mockClient(array $responses): Client
    {
        $mock    = new MockHandler($responses);
        $handler = HandlerStack::create($mock);
        $http    = new HttpClient(['handler' => $handler]);

        $client = new Client('test-client-id', 'test-secret', 'https://malipo.one');

        // Inject mock HTTP client via reflection
        $ref = new \ReflectionProperty(Client::class, 'http');
        $ref->setAccessible(true);
        $ref->setValue($client, $http);

        return $client;
    }

    public function test_creates_payment_link(): void
    {
        $tokenResponse = new Response(200, [], json_encode([
            'token_type'   => 'Bearer',
            'expires_in'   => 86400,
            'access_token' => 'test-token',
        ]));

        $linkResponse = new Response(201, [], json_encode([
            'data' => [
                'id'              => 'abc-123',
                'reference'       => 'ABCD1234',
                'title'           => 'Test Payment',
                'amount'          => 50000.0,
                'currency'        => 'TZS',
                'url'             => 'https://malipo.one/pay/ABCD1234',
                'payment_mode'    => 'single',
                'business_id'     => null,
                'invoice_created' => false,
                'is_active'       => true,
                'expires_at'      => null,
                'created_at'      => '2026-06-20T10:00:00+03:00',
            ],
        ]));

        $client = $this->mockClient([$tokenResponse, $linkResponse]);
        $result = $client->paymentLinks()->create(['title' => 'Test Payment', 'amount' => 50000]);

        $this->assertEquals('ABCD1234', $result['data']['reference']);
        $this->assertEquals('https://malipo.one/pay/ABCD1234', $result['data']['url']);
    }

    public function test_throws_authentication_exception_on_invalid_credentials(): void
    {
        $this->expectException(AuthenticationException::class);

        $client = $this->mockClient([
            new Response(401, [], json_encode(['error' => 'invalid_client'])),
        ]);

        $client->paymentLinks()->create(['title' => 'Test']);
    }

    public function test_throws_validation_exception_on_422(): void
    {
        $this->expectException(ValidationException::class);

        $client = $this->mockClient([
            new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 86400])),
            new Response(422, [], json_encode([
                'message' => 'The given data was invalid.',
                'errors'  => ['title' => ['The title field is required.']],
            ])),
        ]);

        $client->paymentLinks()->create([]);
    }

    private function tokenResponse(): Response
    {
        return new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 86400]));
    }

    private function failureFrom(Response ...$responses): MalipoOneException
    {
        try {
            $this->mockClient($responses)->balance()->get();
        } catch (MalipoOneException $e) {
            return $e;
        }

        $this->fail('Expected an exception.');
    }

    public function test_server_errors_keep_status_and_code(): void
    {
        $e = $this->failureFrom($this->tokenResponse(), new Response(503, [], json_encode([
            'error' => 'not_available', 'message' => 'Not available yet.',
        ])));

        $this->assertSame(503, $e->getStatusCode());
        $this->assertSame('not_available', $e->getErrorCode());
        $this->assertSame('Not available yet.', $e->getMessage());
    }

    public function test_blocked_ip_at_token_request_is_not_a_credentials_error(): void
    {
        $e = $this->failureFrom(new Response(403, [], json_encode(['error' => 'ip_not_allowed', 'message' => 'IP not allowed.'])));

        $this->assertNotInstanceOf(AuthenticationException::class, $e);
        $this->assertSame('ip_not_allowed', $e->getErrorCode());
    }

    public function test_rate_limit_exposes_retry_after(): void
    {
        $e = $this->failureFrom($this->tokenResponse(), new Response(429, ['Retry-After' => '12'], json_encode(['error' => 'too_many_requests'])));

        $this->assertSame(12, $e->getRetryAfter());
    }

    public function test_base_url_sub_folder_is_kept(): void
    {
        $history = [];
        $stack   = HandlerStack::create(new MockHandler([$this->tokenResponse(), new Response(200, [], '{"data":[]}')]));
        $stack->push(\GuzzleHttp\Middleware::history($history));

        $client = new Client('id', 'secret', 'https://localhost/one/public_html/');
        (new \ReflectionProperty(Client::class, 'http'))->setValue($client, new HttpClient(['handler' => $stack]));
        $client->payments()->list(['per_page' => 5]);

        $this->assertSame('https://localhost/one/public_html/oauth/token', (string) $history[0]['request']->getUri());
        $this->assertSame('https://localhost/one/public_html/api/v1/payments?per_page=5', (string) $history[1]['request']->getUri());
    }

    public function test_verifies_webhook_signatures(): void
    {
        $body = '{"id":"abc"}';
        $sign = fn (int $t) => "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", 'whsec_test');

        $this->assertTrue(Webhook::verify($body, $sign(time()), 'whsec_test'));
        $this->assertFalse(Webhook::verify($body . ' ', $sign(time()), 'whsec_test'));
        $this->assertFalse(Webhook::verify($body, $sign(time()), 'whsec_other'));
        $this->assertFalse(Webhook::verify($body, 'garbage', 'whsec_test'));
        $this->assertFalse(Webhook::verify($body, $sign(time() - 3600), 'whsec_test'));
        $this->assertTrue(Webhook::verify($body, $sign(time() - 3600), 'whsec_test', 0));
    }
}
