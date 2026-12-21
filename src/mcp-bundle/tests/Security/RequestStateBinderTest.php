<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Tests\Security;

use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Transport\StreamableHttpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\AI\McpBundle\Security\RequestStateBinder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class RequestStateBinderTest extends TestCase
{
    private RequestStack $requestStack;
    private TokenStorage $tokenStorage;
    private RequestStateBinder $binder;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
        $this->requestStack->push(new Request());
        $this->tokenStorage = new TokenStorage();
        $this->binder = new RequestStateBinder($this->requestStack, $this->tokenStorage);
    }

    public function testBindsTheSameCallOfTheSameUserToTheSameValue()
    {
        $this->logIn('alice');
        $minted = $this->bind('transfer', ['amount' => 10]);

        $this->assertSame($minted, $this->bind('transfer', ['amount' => 10]));
    }

    public function testBindsAnotherUserToAnotherValue()
    {
        $this->logIn('alice');
        $minted = $this->bind('transfer', ['amount' => 10]);

        $this->logIn('bob');

        $this->assertNotSame($minted, $this->bind('transfer', ['amount' => 10]));
    }

    public function testBindsAnAnonymousCallToAnotherValueThanAUser()
    {
        $minted = $this->bind('transfer', ['amount' => 10]);

        $this->logIn('alice');

        $this->assertNotSame($minted, $this->bind('transfer', ['amount' => 10]));
    }

    public function testBindsAnotherToolToAnotherValue()
    {
        $this->logIn('alice');

        $this->assertNotSame($this->bind('transfer', ['amount' => 10]), $this->bind('refund', ['amount' => 10]));
    }

    public function testBindsOtherArgumentsToAnotherValue()
    {
        $this->logIn('alice');

        $this->assertNotSame($this->bind('transfer', ['amount' => 10]), $this->bind('transfer', ['amount' => 1000]));
    }

    public function testPrincipalSetByTheApplicationWins()
    {
        $this->logIn('alice');
        $this->setPrincipal('tenant-1');
        $minted = $this->bind('transfer', ['amount' => 10]);

        $this->logIn('bob');
        $this->assertSame($minted, $this->bind('transfer', ['amount' => 10]));

        $this->setPrincipal('tenant-2');
        $this->assertNotSame($minted, $this->bind('transfer', ['amount' => 10]));
    }

    public function testTokenWithoutUserIdentifiesNoPrincipal()
    {
        $minted = $this->bind('transfer', ['amount' => 10]);

        $this->tokenStorage->setToken(new NullToken());

        $this->assertSame($minted, $this->bind('transfer', ['amount' => 10]));
    }

    public function testBindsWithoutSecurityNorRequest()
    {
        $binder = new RequestStateBinder(new RequestStack());

        $this->assertSame(
            $binder->bind(new CallToolRequest('transfer', ['amount' => 10]), null),
            $binder->bind(new CallToolRequest('transfer', ['amount' => 10]), null),
        );
        $this->assertNotSame(
            $binder->bind(new CallToolRequest('transfer', ['amount' => 10]), null),
            $binder->bind(new CallToolRequest('refund', ['amount' => 10]), null),
        );
    }

    public function testRefusesAPrincipalThatIsNotAString()
    {
        $this->setPrincipal(42);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "mcp.principal" request attribute must be a non-empty string, got "int".');

        $this->bind('transfer', ['amount' => 10]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function bind(string $tool, array $arguments): string
    {
        return $this->binder->bind(new CallToolRequest($tool, $arguments), null);
    }

    private function logIn(string $identifier): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($identifier, null), 'main'));
    }

    private function setPrincipal(mixed $principal): void
    {
        $this->requestStack->getCurrentRequest()?->attributes->set(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $principal);
    }
}
