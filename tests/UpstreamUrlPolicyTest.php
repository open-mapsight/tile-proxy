<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\UpstreamUrlPolicy;
use OpenMapsight\TileProxy\UserException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UpstreamUrlPolicyTest extends TestCase
{
    private const STYLE_CFG = [
        'allowedSchemes' => ['file', 'https'],
        'allowedHosts' => ['tiles.example.test'],
        'allowedPathPrefixes' => ['/srv/assets/fonts/', '/vector/'],
    ];

    #[DataProvider('escapingUrls')]
    public function testDotSegmentsCannotLeaveAnAllowedPathPrefix(string $url): void
    {
        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Upstream URL is not allowed');

        UpstreamUrlPolicy::assertAllowedUpstreamUrl(self::STYLE_CFG, $url);
    }

    public static function escapingUrls(): array
    {
        return [
            'file dot segments' => ['file:///srv/assets/fonts/../../secret/0-255.pbf'],
            'file trailing dot segment' => ['file:///srv/assets/fonts/..'],
            'file percent-encoded dot segments' => ['file:///srv/assets/fonts/%2e%2e/%2E%2E/secret.pbf'],
            'file encoded slash' => ['file:///srv/assets/fonts/..%2f..%2fsecret.pbf'],
            'file NUL byte' => ["file:///srv/assets/fonts/x\0/../../secret.pbf"],
            'file encoded NUL byte' => ['file:///srv/assets/fonts/secret.json%00.pbf'],
            'https dot segments' => ['https://tiles.example.test/vector/../admin/secret.json'],
            'https percent-encoded dot segments' => ['https://tiles.example.test/vector/%2e%2e/admin/secret.json'],
            'https backslash dot segments' => ['https://tiles.example.test/vector/..\\admin/secret.json'],
        ];
    }

    #[DataProvider('allowedUrls')]
    public function testOrdinaryUrlsBelowAnAllowedPrefixStayAllowed(string $url): void
    {
        UpstreamUrlPolicy::assertAllowedUpstreamUrl(self::STYLE_CFG, $url);
        $this->addToAssertionCount(1);
    }

    public static function allowedUrls(): array
    {
        return [
            'file with spaces' => ['file:///srv/assets/fonts/Open Sans Regular/0-255.pbf'],
            'file with dots inside a name' => ['file:///srv/assets/fonts/v1..2/font.v2.pbf'],
            'https tile' => ['https://tiles.example.test/vector/12/2200/1340.pbf'],
            'https dot file' => ['https://tiles.example.test/vector/.well-known/style.json'],
            'https query with dots' => ['https://tiles.example.test/vector/style.json?path=../x'],
        ];
    }
}
