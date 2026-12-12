<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Agent\Bridge\ContextDev\ContextDev;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Result\ToolCall;

require_once dirname(__DIR__).'/bootstrap.php';

$toolbox = new Toolbox([new ContextDev(http_client(), env('CONTEXT_DEV_API_KEY'))], logger: logger());
$result = $toolbox->execute(new ToolCall('search', 'context_search', ['query' => 'site:symfony.com/doc/current/ Messenger component messages transports', 'numResults' => 3]));

echo json_encode($result->getResult(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR).\PHP_EOL.\PHP_EOL;

print_sources($result->getSources());
