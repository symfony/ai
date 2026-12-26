<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tool;

/**
 * An effect a tool declares to have on its environment.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
enum Effect
{
    case ReadOnly;
    case Destructive;
    case Idempotent;
    case OpenWorld;
}
