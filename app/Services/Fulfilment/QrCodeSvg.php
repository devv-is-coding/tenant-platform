<?php

namespace App\Services\Fulfilment;

use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Draws a code as an inline SVG QR image, dark on white so any phone camera
 * reads it, through the same library Fortify draws two-factor codes with.
 */
class QrCodeSvg
{
    /**
     * Draw the text as an SVG QR code of the given size in pixels.
     */
    public function render(string $text, int $size = 320): string
    {
        $svg = (new Writer(new ImageRenderer(
            new RendererStyle($size, 2, null, null, Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(24, 24, 27))),
            new SvgImageBackEnd,
        )))->writeString($text);

        return trim(substr($svg, strpos($svg, "\n") + 1));
    }
}
