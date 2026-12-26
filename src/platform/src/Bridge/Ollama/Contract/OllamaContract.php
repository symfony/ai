<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama\Contract;

use Symfony\AI\Platform\Bridge\Decision\Contract\InputNormalizer;
use Symfony\AI\Platform\Bridge\Decision\Contract\QuestionNormalizer;
use Symfony\AI\Platform\Contract;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Joshua Behrens <code@joshua-behrens.de>
 */
final class OllamaContract extends Contract
{
    /**
     * @param NormalizerInterface[] $normalizers
     */
    public static function create(array $normalizers = []): Contract
    {
        return parent::create([
            new MessageBagNormalizer(),
            new ToolCallMessageNormalizer(),
            new ToolCallNormalizer(),
            new UserMessageNormalizer(),
            new InputNormalizer(),
            new QuestionNormalizer(),
            ...$normalizers,
        ]);
    }
}
