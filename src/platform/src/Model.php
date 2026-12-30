<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform;

use Symfony\AI\Platform\Exception\InvalidArgumentException;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
class Model
{
    /**
     * @param non-empty-string      $name
     * @param Capability[]          $capabilities
     * @param array<string, mixed>  $options      The default options for the model usage
     * @param non-empty-string|null $label        The human-readable name, defaults to the model name
     */
    public function __construct(
        private readonly string $name,
        private readonly array $capabilities = [],
        private readonly array $options = [],
        private readonly ?string $label = null,
    ) {
        if ('' === trim($name)) {
            throw new InvalidArgumentException('Model name cannot be empty.');
        }

        if (null !== $label && '' === trim($label)) {
            throw new InvalidArgumentException('Model label cannot be empty.');
        }
    }

    /**
     * @return non-empty-string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return non-empty-string
     */
    public function getLabel(): string
    {
        return $this->label ?? $this->name;
    }

    /**
     * @return Capability[]
     */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    public function supports(Capability $capability): bool
    {
        return $capability->equalsOneOf($this->capabilities);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }
}
