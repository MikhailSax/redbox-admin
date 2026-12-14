<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A piece of the map around a point with a pin on it, for print (the commercial proposal PDF).
 * Taken from the Yandex Static API 1.x (no key needed) and cached, since a structure does not move.
 */
class StaticMap
{
    private const URL = 'https://static-maps.yandex.ru/1.x/';
    // the API answers with at most 650×450 px
    private const MAX_WIDTH = 650;
    private const MAX_HEIGHT = 450;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * JPEG of the map, or null when the map service does not answer with an image
     * (a failure is remembered for a short while, so that a PDF does not wait on every item).
     */
    public function jpeg(float $latitude, float $longitude, int $width, int $height, int $zoom = 16): ?string
    {
        $width = min($width, self::MAX_WIDTH);
        $height = min($height, self::MAX_HEIGHT);
        $point = \sprintf('%.6F,%.6F', $longitude, $latitude);
        $key = 'static-map-'.md5(implode('|', [$point, $width, $height, $zoom]));

        $jpeg = $this->cache->get($key, function (ItemInterface $item) use ($point, $width, $height, $zoom): string {
            $jpeg = $this->fetch($point, $width, $height, $zoom);
            $item->expiresAfter(null === $jpeg ? 600 : 90 * 86400);

            return $jpeg ?? '';
        });

        return '' === $jpeg ? null : $jpeg;
    }

    private function fetch(string $point, int $width, int $height, int $zoom): ?string
    {
        try {
            $response = $this->httpClient->request('GET', self::URL, [
                'query' => [
                    'll' => $point,
                    'z' => $zoom,
                    'size' => $width.','.$height,
                    'l' => 'map',
                    'pt' => $point.',pm2rdl',
                    'lang' => 'ru_RU',
                ],
                'timeout' => 8,
            ]);
            $data = 200 === $response->getStatusCode() ? $response->getContent() : '';
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Static map is not available: {message}', ['message' => $e->getMessage()]);

            return null;
        }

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
