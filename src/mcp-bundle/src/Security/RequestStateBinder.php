<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Security;

use Mcp\Schema\JsonRpc\Request;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Stateless\OriginatingRequestBinder;
use Mcp\Server\Stateless\RequestStateBinderInterface;
use Mcp\Server\Transport\StreamableHttpTransport;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Binds the request state of a multi-round-trip call to the call it was issued for and to the user who made it.
 *
 * The user is the one a handshake-era session is bound to: the "mcp.principal" request attribute, or else the
 * identifier of the authenticated user.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 *
 * @internal
 */
final class RequestStateBinder implements RequestStateBinderInterface
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
    }

    public function bind(Request $request, ?AccessToken $accessToken): string
    {
        return json_encode([
            'request' => (new OriginatingRequestBinder())->bind($request, $accessToken),
            'principal' => $this->principal(),
        ], \JSON_THROW_ON_ERROR);
    }

    // Keep in sync with McpController::identifyPrincipal().
    private function principal(): ?string
    {
        $principal = $this->requestStack->getCurrentRequest()?->attributes->get(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE);
        if (null !== $principal) {
            if (!\is_string($principal) || '' === $principal) {
                throw new LogicException(\sprintf('The "%s" request attribute must be a non-empty string, got "%s".', StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, get_debug_type($principal)));
            }

            return $principal;
        }

        $identifier = $this->tokenStorage?->getToken()?->getUserIdentifier();
        if (null === $identifier || '' === $identifier) {
            return null;
        }

        return $identifier;
    }
}
