<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Pieces of the map around points with a pin on each, for print (the commercial proposal PDF).
 * Taken from the Yandex Static API 1.x (no key needed) and cached, since a structure does not move.
 * The maps of one document are fetched at once, within one time budget: a slow map service
 * leaves some places without a map instead of failing the request that builds the document.
 */
class StaticMap
{
    private const URL = 'https://static-maps.yandex.ru/1.x/';
    // the API answers with at most 650×450 px
    private const MAX_WIDTH = 650;
    private const MAX_HEIGHT = 450;
    // seconds for all the maps of one call together
    private const BUDGET = 10.0;
    private const TTL = 90 * 86400;
    // a failure is remembered for a short while, so that every PDF does not wait on a dead service
    private const FAILURE_TTL = 600;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function jpeg(float $latitude, float $longitude, int $width, int $height, int $zoom = 16): ?string
    {
        return $this->jpegs([0 => [$latitude, $longitude]], $width, $height, $zoom)[0];
    }

    /**
     * @template K of array-key
     *
     * @param array<K, array{float, float}> $points latitude, longitude
     *
     * @return array<K, string|null> JPEG of the map of each point, null when the map service gave no image in time
     */
    public function jpegs(array $points, int $width, int $height, int $zoom = 16): array
    {
        $width = min($width, self::MAX_WIDTH);
        $height = min($height, self::MAX_HEIGHT);

        $maps = $keys = [];
        foreach ($points as $id => [$latitude, $longitude]) {
            $point = \sprintf('%.6F,%.6F', $longitude, $latitude);
            $keys[$id] = ['static-map-'.md5(implode('|', [$point, $width, $height, $zoom])), $point];
            $maps[$id] = null;
        }

        try {
            $cached = $this->cache->getItems(array_unique(array_column($keys, 0)));
            $items = [];
            foreach ($cached as $key => $item) {
                $items[$key] = $item;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Static map cache is not available: {message}', ['message' => $e->getMessage()]);
            $items = [];
        }

        /** @var array<string, ResponseInterface> $responses cache key => response */
        $responses = [];
        foreach ($keys as $id => [$key, $point]) {
            $item = $items[$key] ?? null;
            if (null !== $item && $item->isHit()) {
                $maps[$id] = '' === $item->get() ? null : $item->get();
            } elseif (!isset($responses[$key])) {
                $responses[$key] = $this->request($point, $width, $height, $zoom);
            }
        }

        $fetched = $this->collect($responses);
        foreach ($keys as $id => [$key]) {
            if (\array_key_exists($key, $fetched)) {
                $maps[$id] = $fetched[$key];
            }
        }

        foreach ($fetched as $key => $jpeg) {
            if (isset($items[$key])) {
                $this->cache->saveDeferred($items[$key]->set($jpeg ?? '')->expiresAfter(null === $jpeg ? self::FAILURE_TTL : self::TTL));
            }
        }
        try {
            $this->cache->commit();
        } catch (\Throwable $e) {
            $this->logger->warning('Static maps are not cached: {message}', ['message' => $e->getMessage()]);
        }

        return $maps;
    }

    private function request(string $point, int $width, int $height, int $zoom): ResponseInterface
    {
        return $this->httpClient->request('GET', self::URL, [
            'query' => [
                'll' => $point,
                'z' => $zoom,
                'size' => $width.','.$height,
                'l' => 'map',
                'pt' => $point.',pm2rdl',
                'lang' => 'ru_RU',
            ],
            'timeout' => 5,
            'max_duration' => self::BUDGET,
        ]);
    }

    /**
     * Waits for all the responses at once, at most for the budget; whatever is late is cancelled.
     *
     * @param array<string, ResponseInterface> $responses
     *
     * @return array<string, string|null>
     */
    private function collect(array $responses): array
    {
        if (!$responses) {
            return [];
        }

        $keys = new \SplObjectStorage();
        foreach ($responses as $key => $response) {
            $keys[$response] = $key;
        }

        $maps = [];
        $deadline = microtime(true) + self::BUDGET;
        try {
            foreach ($this->httpClient->stream($responses, 1.0) as $response => $chunk) {
                try {
                    if ($chunk->isTimeout()) {
                        // no byte within a second: just check the deadline below
                    } elseif ($chunk->isLast()) {
                        $status = $response->getStatusCode();
                        $maps[$keys[$response]] = 200 === $status ? $this->toJpeg($response->getContent()) : null;
                        if (200 !== $status) {
                            $this->logger->warning('Static map service answered {status}', ['status' => $status]);
                        }
                    }
                } catch (ExceptionInterface $e) {
                    $maps[$keys[$response]] = null;
                    $this->logger->warning('Static map is not available: {message}', ['message' => $e->getMessage()]);
                }
                if (microtime(true) > $deadline) {
                    break;
                }
            }
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Static maps are not available: {message}', ['message' => $e->getMessage()]);
        }

        foreach ($responses as $key => $response) {
            if (!\array_key_exists($key, $maps)) {
                $response->cancel();
                $maps[$key] = null;
            }
        }
        if (\in_array(null, $maps, true)) {
            $this->logger->warning('{count} of {total} static maps are not available', ['count' => \count(array_keys($maps, null, true)), 'total' => \count($maps)]);
        }

        return $maps;
    }

    private function toJpeg(string $data): ?string
    {
        $image = '' !== $data ? @imagecreatefromstring($data) : false;
        if (false === $image) {
            return null;
        }

        // flatten onto white: the PNG may have a palette or transparency that JPEG does not keep
        $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        ob_start();
        imagejpeg($canvas, null, 90);

        return (string) ob_get_clean();
    }
}
