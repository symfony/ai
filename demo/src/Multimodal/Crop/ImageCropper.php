<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Multimodal\Crop;

use App\Multimodal\Crop\Image\Calculator;
use App\Multimodal\Crop\Image\CroppingTarget;
use App\Multimodal\Crop\Image\ImageSize;
use App\Multimodal\Crop\Image\Resampler;
use Symfony\AI\Platform\Message\Content\Image;

final readonly class ImageCropper
{
    public function __construct(
        private Analyzer $analyzer,
        private Calculator $calculator,
        private Resampler $resampler,
    ) {
    }

    public function crop(string $imageDataUrl, CroppingTarget $target): string
    {
        $image = Image::fromDataUrl($imageDataUrl);
        $mimeType = $image->getFormat();

        $info = getimagesizefromstring($image->asBinary());
        if (false === $info) {
            throw new \InvalidArgumentException('The provided data is not a valid image.');
        }

        $relevantArea = $this->analyzer->getRelevantArea($imageDataUrl);
        $resampling = $this->calculator->calculate(new ImageSize($info[0], $info[1]), $relevantArea, $target);
        $output = $this->resampler->resample($image->asBinary(), $mimeType, $resampling);

        return 'data:'.$mimeType.';base64,'.base64_encode($output);
    }
}
