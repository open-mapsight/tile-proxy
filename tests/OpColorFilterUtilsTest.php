<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\OpColorFilterUtils;
use PHPUnit\Framework\TestCase;

class OpColorFilterUtilsTest extends TestCase
{
    public function testRgbToHsl(): void
    {
        // White
        $this->assertEquals([0.0, 0.0, 1.0], OpColorFilterUtils::rgbToHsl(255, 255, 255));
        // Black
        $this->assertEquals([0.0, 0.0, 0.0], OpColorFilterUtils::rgbToHsl(0, 0, 0));
        // Red
        $this->assertEquals([0.0, 1.0, 0.5], OpColorFilterUtils::rgbToHsl(255, 0, 0));
    }

    public function testRgbToHslTreatsGreysAsAchromatic(): void
    {
        $this->assertEquals([0.0, 0.0, 0.5], OpColorFilterUtils::rgbToHsl(128, 128, 128));
        $this->assertEquals([0.0, 0.0, 0.2], OpColorFilterUtils::rgbToHsl(51, 51, 51));
        // Float channels make the chroma 0.0 instead of int 0.
        $this->assertEquals([0.0, 0.0, 1.0], OpColorFilterUtils::rgbToHsl(255.0, 255.0, 255.0));
        $this->assertEquals([0.0, 0.0, 0.0], OpColorFilterUtils::rgbToHsl(0.0, 0.0, 0.0));
    }

    public function testManipulatePixelsHslHandlesGreyPixels(): void
    {
        $png = self::solidPng(2, 2, 128, 128, 128);

        $out = OpColorFilterUtils::manipulatePixelsHsl($png, static fn ($h, $s, $l) => [$h, $s, $l]);

        $rgb = OpColorFilterUtils::colorToRgb(imagecolorat(imagecreatefromstring($out), 1, 1));
        $this->assertSame($rgb[0], $rgb[1]);
        $this->assertSame($rgb[1], $rgb[2]);
        $this->assertEqualsWithDelta(128, $rgb[0], 1);
    }

    public function testManipulatePixelsHslVisitsEveryPixelOfANonSquareImage(): void
    {
        $png = self::solidPng(3, 1, 200, 40, 40);

        $out = OpColorFilterUtils::manipulatePixelsHsl($png, static fn ($h, $s, $l) => [$h, $s, 0.0]);

        $img = imagecreatefromstring($out);
        $this->assertSame([3, 1], [imagesx($img), imagesy($img)]);
        foreach ([0, 1, 2] as $x) {
            $this->assertSame([0, 0, 0], OpColorFilterUtils::colorToRgb(imagecolorat($img, $x, 0)), 'pixel ' . $x);
        }
    }

    private static function solidPng(int $width, int $height, int $r, int $g, int $b): string
    {
        $img = imagecreatetruecolor($width, $height);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        ob_start();
        imagepng($img);

        return (string)ob_get_clean();
    }

    public function testHslToRgb(): void
    {
        // White
        $this->assertEquals([255, 255, 255], OpColorFilterUtils::hslToRgb(0.0, 0.0, 1.0));
        // Black
        $this->assertEquals([0, 0, 0], OpColorFilterUtils::hslToRgb(0.0, 0.0, 0.0));
        // Red
        $this->assertEquals([255, 0, 0], OpColorFilterUtils::hslToRgb(0.0, 1.0, 0.5));
    }

    public function testColorToRgbAndBack(): void
    {
        $r = 100;
        $g = 150;
        $b = 200;
        $color = OpColorFilterUtils::rgbToColor($r, $g, $b);
        $this->assertEquals([$r, $g, $b], OpColorFilterUtils::colorToRgb($color));
    }

    public function testReducedSaturation(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick extension not loaded');
        }
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not loaded');
        }

        $img = imagecreatetruecolor(1, 1);
        imagesetpixel($img, 0, 0, imagecolorallocate($img, 255, 0, 0)); // Pure red
        ob_start();
        imagepng($img);
        $data = ob_get_clean();

        $processedData = OpColorFilterUtils::reducedSaturation($data);
        $processedImg = imagecreatefromstring($processedData);
        $rgb = imagecolorat($processedImg, 0, 0);
        $colors = imagecolorsforindex($processedImg, $rgb);

        // Saturation should be reduced. Original red (255,0,0) HSL is (0, 1, 0.5)
        // reducedSaturation uses 0.1 saturation.
        // HSL (0, 0.1, 0.5) -> RGB (140, 115, 115) roughly
        $this->assertLessThan(255, $colors['red']);
        $this->assertGreaterThan(0, $colors['green']);
        $this->assertGreaterThan(0, $colors['blue']);
    }
}
