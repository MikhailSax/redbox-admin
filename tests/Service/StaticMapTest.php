<?php

namespace App\Tests\Service;

use App\Service\StaticMap;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class StaticMapTest extends TestCase
{
    public function testMapWithPinIsTakenOnceAndGivenAsJpeg(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return new MockResponse(self::png(40, 30), ['http_code' => 200]);
        });
        $map = new StaticMap($client, new ArrayAdapter(), new NullLogger());

        $jpeg = $map->jpeg(55.75, 37.62, 448, 435);
        $again = $map->jpeg(55.75, 37.62, 448, 435);

        self::assertSame("\xFF\xD8", substr((string) $jpeg, 0, 2));
        self::assertSame($jpeg, $again);
        self::assertCount(1, $requests, 'the map of a point is cached');
        parse_str((string) parse_url($requests[0], \PHP_URL_QUERY), $query);
        // Yandex wants longitude first
        self::assertSame('37.620000,55.750000', $query['ll']);
        self::assertSame('37.620000,55.750000,pm2rdl', $query['pt']);
        self::assertSame('448,435', $query['size']);
    }

    public function testSizeIsCappedByTheApiLimits(): void
    {
        $url = null;
        $client = new MockHttpClient(static function (string $method, string $requested) use (&$url) {
            $url = $requested;

            return new MockResponse(self::png(10, 10));
        });

        (new StaticMap($client, new ArrayAdapter(), new NullLogger()))->jpeg(55.75, 37.62, 1000, 900);

        parse_str((string) parse_url((string) $url, \PHP_URL_QUERY), $query);
        self::assertSame('650,450', $query['size']);
    }

    public function testNoMapWhenTheServiceFails(): void
    {
        $map = new StaticMap(new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('not an image'),
        ]), new ArrayAdapter(), new NullLogger());

        self::assertNull($map->jpeg(55.75, 37.62, 400, 400));
        self::assertNull($map->jpeg(55.76, 37.62, 400, 400));
    }

    public function testMapsOfAPlanAreFetchedTogetherAndOnlyMissingOnes(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return new MockResponse(self::png(10, 10));
        });
        $map = new StaticMap($client, new ArrayAdapter(), new NullLogger());
        $map->jpeg(55.75, 37.62, 400, 400);

        $maps = $map->jpegs([7 => [55.75, 37.62], 8 => [55.76, 37.63], 9 => [55.75, 37.62]], 400, 400);

        self::assertSame([7, 8, 9], array_keys($maps));
        self::assertNotNull($maps[8]);
        self::assertSame($maps[7], $maps[9]);
        self::assertCount(2, $requests, 'the cached point is not asked again, the same point is asked once');
    }

    public function testFailureIsRememberedSoTheNextPdfDoesNotWaitAgain(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls) {
            ++$calls;

            return new MockResponse('', ['http_code' => 429]);
        });
        $map = new StaticMap($client, new ArrayAdapter(), new NullLogger());

        self::assertNull($map->jpeg(55.75, 37.62, 400, 400));
        self::assertNull($map->jpeg(55.75, 37.62, 400, 400));
        self::assertSame(1, $calls);
    }

    public function testNetworkErrorGivesNoMapInsteadOfAnException(): void
    {
        $map = new StaticMap(new MockHttpClient([
            new MockResponse([new \RuntimeException('connection reset')]),
        ]), new ArrayAdapter(), new NullLogger());

        self::assertNull($map->jpeg(55.75, 37.62, 400, 400));
    }

    private static function png(int $width, int $height): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($width, $height));

        return (string) ob_get_clean();
    }
}
