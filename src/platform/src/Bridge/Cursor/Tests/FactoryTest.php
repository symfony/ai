<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\Factory;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

final class FactoryTest extends TestCase
{
    use FakeCliTrait;

    public function testCreatesAPlatformThatRunsTheCli()
    {
        $platform = Factory::createPlatform(cliBinary: $this->createFakeCli(), workspace: $this->directory, environment: ['FAKE_CURSOR_DIRECTORY' => $this->directory]);

        $result = $platform->invoke('auto', 'Hi');

        $this->assertSame('Let me look.Done.', $result->asText());
        $this->assertSame('session-1', $result->getMetadata()->get('session_id'));
        $this->assertInstanceOf(TokenUsageInterface::class, $result->getMetadata()->get('token_usage'));
    }
}
