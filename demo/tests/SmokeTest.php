<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

#[CoversNothing]
final class SmokeTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testIndex()
    {
        $client = static::createClient();
        $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Welcome to the Symfony AI Demo');
        $this->assertSelectorCount(4, '.demo-card');
        $this->assertSelectorCount(14, '.demo-card-mode');
    }

    #[DataProvider('provideGroups')]
    public function testGroupOpensItsFirstMode(string $path, string $firstMode, int $modes)
    {
        $client = static::createClient();
        $client->request('GET', $path);

        $this->assertResponseRedirects($firstMode);

        $client->followRedirect();

        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount($modes, '.mode-switch-link');
        $this->assertSelectorExists(\sprintf('.mode-switch-link.is-active[href="%s"]', $firstMode));
        $this->assertSelectorExists(\sprintf('.app-nav-link.is-active[href="%s"]', $path));
    }

    /**
     * @return iterable<array{string, string, int}>
     */
    public static function provideGroups(): iterable
    {
        yield 'Structured Output' => ['/structured', '/structured/recipe', 4];
        yield 'Multi-Modal' => ['/multimodal', '/multimodal/video', 3];
        yield 'Agents' => ['/agents', '/agents/mcp', 3];
    }

    #[DataProvider('provideChats')]
    public function testChats(string $path, string $expectedHeadline)
    {
        $client = static::createClient();
        $client->request('GET', $path);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h4', $expectedHeadline);
        $this->assertSelectorCount(1, '.chat-form button');
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function provideChats(): iterable
    {
        yield 'Knowledge' => ['/knowledge', 'Ask the sources you switch on'];
        yield 'Recipe' => ['/structured/recipe', 'Cooking Recipes'];
        yield 'Image Editing' => ['/multimodal/image-editing', 'Edit a Picture'];
        yield 'MCP' => ['/agents/mcp', 'Remote MCP Servers'];
        yield 'Handoff' => ['/agents/handoff', 'Elephant Hosting Support'];
    }

    public function testCrop()
    {
        $client = static::createClient();
        $client->request('GET', '/multimodal/crop');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.chat-name', 'Smart Image Cropping');
        $this->assertSelectorCount(3, 'input[name="ratio"]');
        $this->assertSelectorCount(4, 'input[name="width"]');
        $this->assertSelectorCount(5, 'button[data-live-action-param="selectPreset"]');
    }

    public function testPartyGame()
    {
        $client = static::createClient();
        $client->request('GET', '/structured/party-game');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.chat-name', 'Will the AI Buy It?');
        $this->assertSelectorCount(3, '.party-seg button');
    }

    public function testModeration()
    {
        $client = static::createClient();
        $client->request('GET', '/structured/moderation');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.chat-name', 'Comment Moderation');
        $this->assertSelectorTextContains('.moderation-heading h3', '0 comments');
    }

    public function testKnowledgeSourcesArePreselected()
    {
        $client = static::createClient();
        $client->request('GET', '/knowledge?sources=blog,youtube');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(4, '.source-toggle');
        $this->assertSelectorCount(2, '.source-toggle[aria-pressed="true"]');
        $this->assertSelectorExists('.app-nav-link.is-active[href="/knowledge"]');
    }
}
