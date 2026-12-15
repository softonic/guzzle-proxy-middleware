<?php

namespace Softonic\Proxy\Guzzle\Middleware\Repositories;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Softonic\Proxy\Guzzle\Middleware\Exceptions\ProxiesNotAvailable;

class SslPrivateProxyTest extends TestCase
{
    private const FAKE_API_KEY = 'fake-api-key-0000';

    private const LIST_URL = 'https://www.sslprivateproxy.com/api/v1/fake-api-key-0000/listproxies/';

    private GuzzleClient $client;

    private SslPrivateProxy $sslPrivateProxy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Mockery::mock(GuzzleClient::class);

        $cacheItem = Mockery::mock(CacheItemInterface::class);
        $cacheItem->shouldReceive('isHit')
            ->once()
            ->andReturnFalse();
        $cacheItem->shouldReceive('set');
        $cacheItem->shouldReceive('expiresAfter');

        $cache = Mockery::mock(CacheItemPoolInterface::class);
        $cache->shouldReceive('getItem')
            ->once()
            ->with('ssl_private_proxy_list')
            ->andReturn($cacheItem);
        $cache->shouldReceive('save');


        $this->sslPrivateProxy = new SslPrivateProxy($this->client, $cache, self::FAKE_API_KEY);
    }

    /**
     * @test
     */
    public function whenProxyIsUnavailableDueToAnHttpErrorItShouldThrowAnExceptionWithoutTheApiKey()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andThrow(new RequestException(
                'Server error: `GET ' . self::LIST_URL . '` resulted in a `503 Service Unavailable` response',
                new Request('GET', self::LIST_URL),
                new Response(503)
            ));

        try {
            $this->sslPrivateProxy->get();
            $this->fail('ProxiesNotAvailable was not thrown');
        } catch (ProxiesNotAvailable $e) {
            $this->assertSame(
                'Could not fetch the proxy list: Server error: `GET https://www.sslprivateproxy.com/api/v1/[REDACTED]'
                . '/listproxies/` resulted in a `503 Service Unavailable` response',
                $e->getMessage()
            );
            $this->assertStringNotContainsString(self::FAKE_API_KEY, $e->getMessage());
            $this->assertSame(503, $e->getCode());
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * @test
     */
    public function whenProxyIsUnavailableDueToAConnectionErrorItShouldThrowAnExceptionWithoutTheApiKey()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andThrow(new ConnectException(
                'cURL error 28: Operation timed out after 5000 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for ' . self::LIST_URL,
                new Request('GET', self::LIST_URL)
            ));

        try {
            $this->sslPrivateProxy->get();
            $this->fail('ProxiesNotAvailable was not thrown');
        } catch (ProxiesNotAvailable $e) {
            $this->assertStringContainsString('cURL error 28: Operation timed out', $e->getMessage());
            $this->assertStringContainsString('https://www.sslprivateproxy.com/api/v1/[REDACTED]/listproxies/', $e->getMessage());
            $this->assertStringNotContainsString(self::FAKE_API_KEY, $e->getMessage());
            $this->assertSame(0, $e->getCode());
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * @test
     */
    public function whenProxyIsNotAvailableDueToAnEmptyResponseItShouldThrowAnException()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], ''));

        $this->expectException(ProxiesNotAvailable::class);
        $this->expectExceptionMessage('Proxy response was not successful');

        $this->sslPrivateProxy->get();
    }

    /**
     * @test
     */
    public function whenProxyIsAvailableItShouldReturnIt()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], 'ip:port:user:pass'));

        $result = $this->sslPrivateProxy->get();

        $this->assertEquals('http://user:pass@ip:port', $result);
    }

    /**
     * @test
     */
    public function whenProxyListHasSeveralLinesItShouldSkipBlankOnesAndIgnoreLineEndings()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], "1.2.3.4:8080:user:pass\r\n\r\n5.6.7.8:8080:user2:pass2\r\n"));

        $result = $this->sslPrivateProxy->get();

        $this->assertContains($result, ['http://user:pass@1.2.3.4:8080', 'http://user2:pass2@5.6.7.8:8080']);
    }

    /**
     * @test
     */
    public function whenProxyListHasALineWithTooManyFieldsItShouldThrowAnException()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], 'body{margin:0;padding:0;font-family:x;background:#fff}'));

        $this->expectException(ProxiesNotAvailable::class);
        $this->expectExceptionMessage('Unexpected proxy list line 1 with 5 fields');

        $this->sslPrivateProxy->get();
    }

    /**
     * @test
     */
    public function whenProxyListHasAMalformedLineItShouldThrowAnException()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], "<!DOCTYPE html>\n<html>Too many requests</html>"));

        $this->expectException(ProxiesNotAvailable::class);
        $this->expectExceptionMessage('Unexpected proxy list line 1 with 1 fields');

        $this->sslPrivateProxy->get();
    }

    /**
     * @test
     */
    public function whenProxyListHasALineWithMissingFieldsItShouldThrowAnException()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], "ip:port:user:pass\nip:port:user"));

        $this->expectException(ProxiesNotAvailable::class);
        $this->expectExceptionMessage('Unexpected proxy list line 2 with 3 fields');

        $this->sslPrivateProxy->get();
    }

    /**
     * @test
     */
    public function whenProxyListHasAMalformedLineItShouldNotExposeItsCredentials()
    {
        $this->client->shouldReceive('get')
            ->once()
            ->with(self::LIST_URL)
            ->andReturn(new Response(200, [], '192.0.2.1:8080:fake-user:fake-password:extra'));

        try {
            $this->sslPrivateProxy->get();
            $this->fail('ProxiesNotAvailable was not thrown');
        } catch (ProxiesNotAvailable $e) {
            $this->assertSame('Unexpected proxy list line 1 with 5 fields', $e->getMessage());
            $this->assertStringNotContainsString('fake-user', $e->getMessage());
            $this->assertStringNotContainsString('fake-password', $e->getMessage());
        }
    }
}
