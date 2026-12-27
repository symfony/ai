<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Knowledge\Document;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Bridge\Mistral\Ocr\Result\OcrResult;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('document_read', 'Reads a PDF or an image at a public URL with OCR, and returns its text as markdown', effects: [Effect::ReadOnly, Effect::OpenWorld])]
final class DocumentReader
{
    public function __construct(
        #[Autowire(service: 'ai.platform.cache.mistral')]
        private readonly PlatformInterface $platform,
    ) {
    }

    /**
     * @param string $url The public URL of the PDF or image
     */
    public function __invoke(string $url): string
    {
        return $this->platform
            ->invoke('mistral-ocr-latest', new DocumentUrl($url), ['prompt_cache_key' => 'ocr'])
            ->asObject(OcrResult::class)
            ->getMarkdown();
    }
}
