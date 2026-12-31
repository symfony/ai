<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Fixtures\Tool;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;

#[AsTool('tool_sources', 'Tool that records some sources')]
final class ToolSources
{
    /**
     * @param string $query Search query
     */
    public function __invoke(string $query, SourceCollection $sources): string
    {
        $foundContent = 'Content of that relevant article.';

        $sources->add(
            new Source('Relevant Article', 'https://example.com/relevant-article', $foundContent),
        );

        return $foundContent;
    }
}
