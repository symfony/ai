<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\Approval;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicy;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ApprovalPolicyTest extends TestCase
{
    /**
     * @param list<string> $expected the tools that need approval
     */
    #[DataProvider('providePolicies')]
    public function testNeedsApproval(ApprovalPolicy $policy, array $expected)
    {
        $tools = [
            'read' => [Effect::ReadOnly],
            'search' => [Effect::ReadOnly, Effect::OpenWorld],
            'append' => [],
            'delete' => [Effect::Destructive],
        ];

        $actual = [];
        foreach ($tools as $name => $effects) {
            $tool = new Tool(new ExecutionReference('Files', $name), $name, '', null, [], $effects);

            if ($policy->needsApproval(new ToolCall('id', $name), $tool)) {
                $actual[] = $name;
            }
        }

        if ($policy->needsApproval(new ToolCall('id', 'unknown'), null)) {
            $actual[] = 'unknown';
        }

        $this->assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{ApprovalPolicy, list<string>}>
     */
    public static function providePolicies(): iterable
    {
        yield 'default' => [new ApprovalPolicy(), ['append', 'delete', 'unknown']];
        yield 'default with exception' => [new ApprovalPolicy([], [], ['append']), ['delete', 'unknown']];
        yield 'one effect' => [new ApprovalPolicy([Effect::Destructive]), ['delete']];
        yield 'several effects' => [new ApprovalPolicy([Effect::Destructive, Effect::OpenWorld]), ['search', 'delete']];
        yield 'effect with exception' => [new ApprovalPolicy([Effect::Destructive, Effect::OpenWorld], [], ['delete']), ['search']];
        yield 'names' => [new ApprovalPolicy([], ['read', 'unknown']), ['read', 'unknown']];
        yield 'effect and names' => [new ApprovalPolicy([Effect::Destructive], ['append']), ['append', 'delete']];
    }
}
