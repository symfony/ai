<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store;

/**
 * Names of the options that store bridges translate to their own wire format.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class StoreOptions
{
    /**
     * Options of the HTTP request sent to the store, like "timeout" or "max_duration".
     *
     * The bridge's own request options cannot be overridden, custom "headers" are merged with
     * the ones of the bridge, and the payload options "body" and "json" are not supported.
     * Stores that don't send HTTP requests, or don't support the option yet, ignore it.
     */
    public const HTTP_OPTIONS = 'http_options';

    private function __construct()
    {
    }
}
