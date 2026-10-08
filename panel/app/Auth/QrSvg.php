<?php

declare(strict_types=1);

namespace App\Auth;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * A QR code as inline SVG markup, made on the server: the panel runs no script, and the code
 * (it carries the authenticator secret) never goes to a third-party service.
 */
final class QrSvg
{
    public static function render(string $text, int $size = 220): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd)))->writeString($text);

        return trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }
}
