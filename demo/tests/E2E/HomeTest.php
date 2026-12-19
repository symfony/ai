<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\E2E;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class HomeTest extends E2ETestCase
{
    public function testAllUseCasesAreLinked()
    {
        $crawler = $this->crawler();

        $this->assertSelectorTextContains('h1', 'Symfony AI');
        $this->assertSelectorCount(4, '.demo-card');

        $groups = $crawler->filter('.demo-card .demo-card-link')->each(static fn ($link) => $link->attr('href'));
        $this->assertSame(['/knowledge', '/structured', '/multimodal', '/agents'], $groups);

        $modes = $crawler->filter('.demo-card .demo-card-mode')->each(static fn ($link) => $link->attr('href'));
        $this->assertSame([
            '/knowledge?sources=blog', '/knowledge?sources=wikipedia', '/knowledge?sources=youtube', '/knowledge?sources=document',
            '/structured/recipe', '/structured/movies', '/structured/party-game', '/structured/moderation',
            '/multimodal/video', '/multimodal/crop', '/multimodal/image-editing',
            '/agents/mcp', '/agents/speech',
        ], $modes);
    }

    public function testModesOfAGroupAreSwitchable()
    {
        $this->client->request('GET', '/structured');
        $this->client->waitForVisibility('#chat-body');
        $this->assertSelectorTextContains('.mode-switch-link.is-active', 'Recipe');

        $this->click('.mode-switch-link[href="/structured/movies"]');
        $this->client->waitForVisibility('.mode-switch-link.is-active[href="/structured/movies"]');

        $this->assertSelectorTextContains('#welcome h4', 'Chat about movies');
        $this->assertSelectorTextContains('.app-nav-link.is-active', 'Structured');
    }

    public function testHowItWorksOpensAsDrawer()
    {
        $this->client->request('GET', '/agents/speech');
        $this->client->waitForVisibility('.drawer-open');

        $this->click('.drawer-open');
        $this->client->waitForVisibility('#how-it-works');

        $this->assertSelectorTextContains('#how-it-works', 'agent: \'youtube_research\'');
        $this->assertSelectorIsNotVisible('.drawer-open');

        $this->click('.drawer-close');
        $this->client->waitForInvisibility('#how-it-works');

        $this->assertSelectorIsVisible('.drawer-open');

        // A click anywhere off the drawer closes it, the bar of the demo included
        $this->click('.drawer-open');
        $this->client->waitForVisibility('#how-it-works');
        $this->click('.chat-name');
        $this->client->waitForInvisibility('#how-it-works');

        $this->assertSelectorIsVisible('.drawer-open');
    }

    public function testProfilerToolbarIsAvailable()
    {
        $this->client->waitForVisibility('.sf-toolbar');

        $this->assertSelectorExists('.sf-toolbar-block-config');
    }

    protected function requiredApiKeys(): array
    {
        return [];
    }
}
