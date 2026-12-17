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

class LazyToolWithIsGrantedOnMethod implements LazyToolInterface
{
    #[IsGrantedTool('ROLE_ADMIN', message: 'No access to LazyToolWithIsGrantedOnMethod tool.')]
    public function __invoke(): string
    {
        return 'done';
    }
}
