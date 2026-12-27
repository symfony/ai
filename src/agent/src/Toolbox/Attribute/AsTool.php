<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Attribute;

use Symfony\AI\Platform\Tool\Effect;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class AsTool
{
    /**
     * @var list<Effect>|null
     */
    public readonly ?array $effects;

    /**
     * @param array<string, mixed>     $metadata Arbitrary custom data attached to the tool, carried to
     *                                           {@see \Symfony\AI\Platform\Tool\Tool::getMetadata()}
     * @param Effect|list<Effect>|null $effects  null if the effects are undeclared, an empty list if none applies
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $method = '__invoke',
        public readonly array $metadata = [],
        Effect|array|null $effects = null,
    ) {
        $this->effects = $effects instanceof Effect ? [$effects] : $effects;
    }
}
