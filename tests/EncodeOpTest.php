<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\Metadata;
use OpenMapsight\TileProxy\MetadataScope;
use OpenMapsight\TileProxy\Ops\EncodeOp;
use OpenMapsight\TileProxy\Result;
use PHPUnit\Framework\TestCase;

class EncodeOpTest extends TestCase
{
    public function testEncodingRaisesNoDeprecationNotices(): void
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($img);
        $png = (string)ob_get_clean();

        $path = sys_get_temp_dir() . '/tile_proxy_encode_' . bin2hex(random_bytes(6));
        $res = new Result(
            ['z' => '0', 'x' => '0', 'y' => '0', 'prefix' => null],
            $path,
            'source',
            new MetadataScope(new Metadata($path . '-.metadata'), '')
        );
        $res->mimeType = 'image/png';
        $res->setData($png);

        // PHP 8.5 deprecates imagedestroy(); every pipeline encode would log a notice.
        $deprecations = [];
        set_error_handler(static function (int $errno, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            $out = (new EncodeOp())(static fn (Result $r): Result => $r, ['mimeType' => 'image/jpeg'], $res);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
        $this->assertSame('image/jpeg', $out->mimeType);
        $this->assertStringStartsWith("\xFF\xD8", (string)$out->getData());
    }
}
