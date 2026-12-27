<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\MessageStore;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\MessageStore\ConversationChain;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\Uuid;

final class ConversationChainTest extends TestCase
{
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function testEveryConversationOfTheChainLeadsToAllOfThem(int $position)
    {
        $store = new InMemoryMessageStore();
        $first = new MessageBag(Message::ofUser('Hello'));
        $second = $this->branch($first);
        $third = $this->branch($second);
        $store->save($third);
        $store->save($second->withContinuation($third->getId()));
        $store->save($first->withContinuation($second->getId()));

        $ids = ConversationChain::ids($store, [$first, $second, $third][$position]->getId());

        $this->assertEquals([$third->getId(), $second->getId(), $first->getId()], $ids);
        $this->assertSame($third, ConversationChain::latest($store, [$first, $second, $third][$position]->getId()));
    }

    public function testAParentThatGoesOnWithoutTheBranchIsNotPartOfTheChain()
    {
        $store = new InMemoryMessageStore();
        $parent = new MessageBag(Message::ofUser('Hello'));
        $branch = $this->branch($parent);
        $store->save($parent);
        $store->save($branch);

        $this->assertEquals([$branch->getId()], ConversationChain::ids($store, $branch->getId()));
        $this->assertEquals([$parent->getId()], ConversationChain::ids($store, $parent->getId()));
        $this->assertSame($parent, ConversationChain::latest($store, $parent->getId()));
    }

    public function testAnUnknownConversationIsOnItsOwn()
    {
        $id = Uuid::v7();

        $this->assertEquals([$id], ConversationChain::ids(new InMemoryMessageStore(), $id));
        $this->assertTrue($id->equals(ConversationChain::latest(new InMemoryMessageStore(), $id)->getId()));
    }

    private function branch(MessageBag $messages): MessageBag
    {
        return $messages->branch($messages->getMessages()[0]->getId(), Message::ofUser('Summary'));
    }
}
