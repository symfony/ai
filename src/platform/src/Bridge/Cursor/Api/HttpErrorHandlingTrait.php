<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Api;

use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @internal
 *
 * @author Gumbraise
 */
trait HttpErrorHandlingTrait
{
    use HttpStatusErrorHandlingTrait;

    private function assertSuccessful(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        if ($status < 400) {
            return;
        }

        if (403 === $status) {
            throw new AuthenticationException($this->extractErrorMessage($response) ?? 'Forbidden');
        }

        // Here 404 is about an agent or a run, not about a model.
        if (404 !== $status) {
            $this->throwOnHttpError($response);
        }

        throw new RuntimeException(\sprintf('Cursor API returned HTTP %d: "%s"', $status, $this->extractErrorMessage($response) ?? 'no error message'));
    }
}
