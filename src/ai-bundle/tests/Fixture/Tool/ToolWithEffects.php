<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Fixture\Tool;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\Effect;

#[AsTool('read', 'Reads', method: 'read', effects: Effect::ReadOnly)]
#[AsTool('append', 'Appends', method: 'append')]
#[AsTool('delete', 'Deletes', method: 'delete', effects: Effect::Destructive)]
final class ToolWithEffects
{
    public function read(): string
    {
        return 'read';
    }

    public function append(): string
    {
        return 'appended';
    }

    public function delete(): string
    {
        return 'deleted';
    }

    #[AsTool('count', 'Counts', effects: Effect::ReadOnly)]
    public function count(): string
    {
        return '1';
    }

    #[AsTool('touch', 'Touches', effects: [])]
    public function touch(): string
    {
        return 'touched';
    }
}
