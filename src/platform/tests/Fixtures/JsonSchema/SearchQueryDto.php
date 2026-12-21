<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Fixtures\JsonSchema;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaProvider;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;

final class SearchQueryDto
{
    public function __construct(
        #[JsonSchemaProvider(StatusProvider::class)]
        public readonly string $status,
        #[JsonSchemaProvider(ColorProvider::class)]
        public readonly string $color,
        #[JsonSchemaProvider(ContextAwareProvider::class, context: ['values' => ['foo', 'bar']])]
        public readonly string $category,
        #[JsonSchemaConstraint(minLength: 3)]
        public readonly string $query,
    ) {
    }

    /**
     * Same shape as a tool method, exercises buildParameters().
     */
    public function search(
        #[JsonSchemaProvider(StatusProvider::class)]
        string $status,
        #[JsonSchemaProvider(ColorProvider::class)]
        string $color,
        #[JsonSchemaProvider(ContextAwareProvider::class, context: ['values' => ['foo', 'bar']])]
        string $category,
        #[JsonSchemaConstraint(minLength: 3)]
        string $query,
    ): string {
        return \sprintf('%s/%s/%s/%s', $status, $color, $category, $query);
    }

    /**
     * Exercises resolution by an arbitrary (non-FQCN) service ID.
     */
    public function searchByServiceId(
        #[JsonSchemaProvider('app.provider.tag')]
        string $tag,
    ): string {
        return $tag;
    }
}
