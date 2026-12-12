<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama\Exception;

use Symfony\AI\Platform\Exception\InvalidArgumentException;

/**
 * Thrown when Ollama reports a capability the bridge cannot map to a model, e.g. the "image"
 * capability of an image-generation model that runs on /api/generate. It stays an
 * InvalidArgumentException so a direct getModel() call keeps rejecting unknown capabilities,
 * while getModels() can single it out to skip that one model instead of failing the whole listing.
 */
final class UnsupportedCapabilityException extends InvalidArgumentException
{
}
