<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tool;

use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Exception\InvalidArgumentException;

/**
 * @phpstan-import-type JsonSchema from Factory
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Tool
{
    /**
     * @var list<Effect>
     */
    private readonly array $effects;

    /**
     * @param JsonSchema|null      $parameters
     * @param array<string, mixed> $metadata   Arbitrary custom data attached to the tool
     * @param Effect|list<Effect>  $effects
     */
    public function __construct(
        private readonly ExecutionReference $reference,
        private readonly string $name,
        private readonly string $description,
        private readonly ?array $parameters = null,
        private readonly array $metadata = [],
        Effect|array $effects = [],
    ) {
        $effects = $effects instanceof Effect ? [$effects] : $effects;

        if (\in_array(Effect::ReadOnly, $effects, true) && \in_array(Effect::Destructive, $effects, true)) {
            throw new InvalidArgumentException(\sprintf('The tool "%s" cannot be read-only and destructive.', $name));
        }

        $this->effects = $effects;
    }

    public function getReference(): ExecutionReference
    {
        return $this->reference;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * @return JsonSchema|null
     */
    public function getParameters(): ?array
    {
        return $this->parameters;
    }

    /**
     * @return list<Effect>
     */
    public function getEffects(): array
    {
        return $this->effects;
    }

    public function isReadOnly(): bool
    {
        return \in_array(Effect::ReadOnly, $this->effects, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function getMetadataValue(string $key, mixed $default = null): mixed
    {
        return $this->metadata[$key] ?? $default;
    }
}
