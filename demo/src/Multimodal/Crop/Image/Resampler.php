<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Multimodal\Crop\Image;

/**
 * Crops the image at the source coordinates from {@see Resampling} and then
 * scales the cropped piece to the target output dimensions.
 *
 * Returns the encoded image bytes; the caller assembles the data URL.
 */
final readonly class Resampler
{
    private const int JPEG_QUALITY = 90;

    public function resample(string $image, string $mimeType, Resampling $resampling): string
    {
        $source = imagecreatefromstring($image);

        if (false === $source) {
            throw new \InvalidArgumentException('The provided data is not a valid image.');
        }

        $cropped = imagecrop($source, [
            'x' => $resampling->srcX,
            'y' => $resampling->srcY,
            'width' => $resampling->srcW,
            'height' => $resampling->srcH,
        ]);

        if (false === $cropped) {
            throw new \RuntimeException('Failed to crop the image.');
        }

        $scaled = imagescale($cropped, $resampling->outW, $resampling->outH);

        if (false === $scaled) {
            throw new \RuntimeException('Failed to scale the image.');
        }

        return $this->encode($scaled, $mimeType);
    }

    private function encode(\GdImage $image, string $mimeType): string
    {
        $encode = match ($mimeType) {
            'image/png' => imagepng(...),
            'image/jpeg' => static fn (\GdImage $image): bool => imagejpeg($image, null, self::JPEG_QUALITY),
            'image/gif' => imagegif(...),
            'image/vnd.wap.wbmp' => imagewbmp(...),
            'image/webp' => imagewebp(...),
            default => throw new \InvalidArgumentException(\sprintf('Mime type "%s" is not supported.', $mimeType)),
        };

        if (false === ob_start()) {
            throw new \RuntimeException('Failed to start output buffering.');
        }

        $ok = $encode($image);
        $bytes = ob_get_clean();

        if (false === $ok || false === $bytes) {
            throw new \RuntimeException('Failed to encode the image.');
        }

        return $bytes;
    }
}
