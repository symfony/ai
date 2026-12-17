<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Contract;

use Symfony\AI\Platform\Bridge\VertexAi\Gemini\Model;
use Symfony\AI\Platform\Contract\Normalizer\ModelContractNormalizer;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model as BaseModel;

/**
 * @author Junaid Farooq <ulislam.junaid125@gmail.com>
 */
final class UserMessageNormalizer extends ModelContractNormalizer
{
    private const MIME_TYPES = [
        'avi' => 'video/avi',
        'flv' => 'video/flv',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'mov' => 'video/mov',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'mpeg' => 'video/mpeg',
        'mpg' => 'video/mpg',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'txt' => 'text/plain',
        'wav' => 'audio/wav',
        'webp' => 'image/webp',
        'wmv' => 'video/wmv',
    ];

    /**
     * @param UserMessage $data
     *
     * @return list<array{text: string}|array{inlineData: array{mimeType: string, data: string}}|array{fileData: array{mimeType: string, fileUri: string}}>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $parts = [];
        foreach ($data->getContent() as $content) {
            if ($content instanceof Text) {
                $parts[] = ['text' => $content->getText()];
            }

            if ($content instanceof File) {
                $parts[] = [
                    'inlineData' => [
                        'mimeType' => $content->getFormat(),
                        'data' => $content->asBase64(),
                    ],
                ];
            }

            if ($content instanceof ImageUrl || $content instanceof DocumentUrl) {
                $parts[] = [
                    'fileData' => [
                        'mimeType' => $this->guessMimeType($content->getUrl()),
                        'fileUri' => $content->getUrl(),
                    ],
                ];
            }
        }

        return $parts;
    }

    protected function supportedDataClass(): string
    {
        return UserMessage::class;
    }

    protected function supportsModel(BaseModel $model): bool
    {
        return $model instanceof Model;
    }

    private function guessMimeType(string $url): string
    {
        $extension = strtolower(pathinfo((string) parse_url($url, \PHP_URL_PATH), \PATHINFO_EXTENSION));

        if (!isset(self::MIME_TYPES[$extension])) {
            throw new InvalidArgumentException(\sprintf('Cannot guess the MIME type of "%s" from its extension; Vertex AI requires one for "fileData".', $url));
        }

        return self::MIME_TYPES[$extension];
    }
}
