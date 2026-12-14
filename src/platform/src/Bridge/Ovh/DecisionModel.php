<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ovh;

use Symfony\AI\Platform\Model;

/**
 * A decision model, served through the "System One" API of OVHcloud AI Endpoints instead of the chat API.
 *
 * It answers the questions of the "questions" option with
 * {@see \Symfony\AI\Platform\Decision\Answer\Answers}.
 *
 * @author Loïc Sapone <loic@sapone.fr>
 */
final class DecisionModel extends Model
{
}
