<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Sqlite;

use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;

/**
 * @internal
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
trait DocumentJsonTrait
{
    /**
     * @param array<mixed> $value
     */
    private function encodeJson(string $id, string $field, array $value): string
    {
        try {
            return json_encode($value, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException(\sprintf('The "%s" of the document "%s" cannot be encoded to JSON: "%s".', $field, $id, $e->getMessage()), previous: $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(string $id, ?string $metadata): array
    {
        if (null === $metadata || '' === $metadata) {
            return [];
        }

        try {
            $decoded = json_decode($metadata, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException(\sprintf('The stored metadata of the document "%s" is not a JSON object.', $id), previous: $e);
        }

        if (!\is_array($decoded)) {
            throw new RuntimeException(\sprintf('The stored metadata of the document "%s" is not a JSON object.', $id));
        }

        return $decoded;
    }
}
