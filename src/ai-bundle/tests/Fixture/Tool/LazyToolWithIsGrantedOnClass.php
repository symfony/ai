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

use Symfony\AI\AiBundle\Security\Attribute\IsGrantedTool;

#[IsGrantedTool('ROLE_ADMIN', message: 'No access to LazyToolWithIsGrantedOnClass tool.')]
class LazyToolWithIsGrantedOnClass implements LazyToolInterface
{
    public function __invoke(): string
    {
        return 'done';
    }
}
