<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Fixtures\StructuredOutput;

use Symfony\Component\Serializer\Attribute\SerializedName;

final class SerializedNameOrder
{
    /**
     * @param list<SerializedNameItem> $items
     */
    public function __construct(
        #[SerializedName('main_item')]
        public SerializedNameItem $mainItem,
        public array $items,
    ) {
    }
}
