<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed;

use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\Vector\Vector;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ResultConverter implements ResultConverterInterface
{
    use HttpStatusErrorHandlingTrait;

    public function supports(Model $model): bool
    {
        return $model instanceof AssetFeed;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        if ($result instanceof RawHttpResult) {
            $response = $result->getObject();

            $this->throwOnHttpError($response);

            // 402 (not enough credits) has no dedicated platform exception
            if ($response->getStatusCode() >= 400) {
                throw new RuntimeException($this->buildHttpErrorMessage($response));
            }
        }

        $data = $result->getData();

        if (!isset($data['data'])) {
            throw new RuntimeException('Response does not contain embedding data.');
        }

        $rows = $data['data'];
        usort($rows, static fn (array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

        return new VectorResult(
            array_map(
                static fn (array $row): Vector => new Vector($row['embedding']),
                $rows,
            ),
        );
    }

    public function getTokenUsageExtractor(): null
    {
        return null;
    }
}
