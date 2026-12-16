<?php

namespace Softonic\Proxy\Guzzle\Middleware\Traits;

use Exception;
use Softonic\Proxy\Guzzle\Middleware\Exceptions\ProxiesNotAvailable;

trait CacheProxiesList
{
    public function getProxyUsingCache()
    {
        try {
            $item = $this->cache->getItem(self::CACHE_KEY);
            if (!$item->isHit()) {
                $proxiesList = $this->getFreshProxyList();

                $item->set($proxiesList);
                $item->expiresAfter(self::CACHE_TTL);
                $this->cache->save($item);
            } else {
                $proxiesList = $item->get();
            }

            return $proxiesList[random_int(0, count($proxiesList) - 1)];
        } catch (ProxiesNotAvailable $e) {
            throw $e;
        } catch (Exception $e) {
            // No previous: the original exception keeps the request, whose URL can include the provider API key.
            throw new ProxiesNotAvailable(
                'Could not fetch the proxy list: ' . $this->maskKey($e->getMessage()),
                is_int($e->getCode()) ? $e->getCode() : 0
            );
        }
    }

    private function maskKey(string $message): string
    {
        return preg_replace('#/api/v1/[^/\s`\'"]+#', '/api/v1/[REDACTED]', $message);
    }
}
