<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\AI\PHPStan\Deprecation\PackageResolver;

/**
 * Forbids named arguments when calling Symfony code of another package, as argument names are not covered by BC.
 * In tests this includes the API of the tested package itself, while examples are free to use them.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @implements Rule<CallLike>
 */
final class ForbidNamedArgumentsRule implements Rule
{
    // see https://symfony.com/doc/current/contributing/code/bc.html
    private const COVERED_NAMES_PATTERN = '/@(?:stable-parameter-names|(?:optional-)?arguments-by-name)\b/';

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
    ) {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        // traits are analysed in the context of the class using them
        $file = $scope->isInTrait() ? $scope->getTraitReflection()->getFileName() : $scope->getFile();
        if (null === $file || $node->isFirstClassCallable()) {
            return [];
        }

        $namedArguments = array_filter($node->getArgs(), static fn (Node\Arg $arg): bool => null !== $arg->name);
        if ([] === $namedArguments) {
            return [];
        }

        $method = $this->resolveMethod($node, $scope);
        if (null === $method || !$this->isForbidden($method, $file)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf('Named arguments are forbidden when calling "%s", use positional arguments instead.', $method->getDeclaringClass()->getName()))
                ->line($node->getStartLine())
                ->identifier('symfonyAi.forbidNamedArguments')
                ->tip('Argument names are not covered by the Symfony BC promise.')
                ->build(),
        ];
    }

    private function resolveMethod(CallLike $node, Scope $scope): ?ExtendedMethodReflection
    {
        if ($node instanceof New_) {
            if (!$node->class instanceof Name) {
                return null;
            }

            $className = $scope->resolveName($node->class);

            if (!$this->reflectionProvider->hasClass($className)) {
                return null;
            }

            $class = $this->reflectionProvider->getClass($className);
            if (!$class->hasConstructor()) {
                return null;
            }

            $constructor = $class->getConstructor();

            // argument names of attributes are covered by BC
            if ($class->isAttributeClass() || $constructor->getDeclaringClass()->isAttributeClass()) {
                return null;
            }

            return $constructor;
        }

        if ($node instanceof StaticCall) {
            if (!$node->class instanceof Name || !$node->name instanceof Identifier) {
                return null;
            }

            $type = $scope->resolveTypeByName($node->class);
            $methodName = $node->name->toString();
        } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
            if (!$node->name instanceof Identifier) {
                return null;
            }

            $type = $scope->getType($node->var);
            $methodName = $node->name->toString();
        } else {
            return null;
        }

        if (!$type->hasMethod($methodName)->yes()) {
            return null;
        }

        return $type->getMethod($methodName, $scope);
    }

    private function isForbidden(ExtendedMethodReflection $method, string $callingFile): bool
    {
        $class = $method->getDeclaringClass();
        $className = $class->getName();
        if (!str_starts_with($className, 'Symfony\\') || str_contains($className, '\\Tests\\') || str_starts_with($className, 'Symfony\\AI\\PHPStan\\')) {
            return false;
        }

        if (1 === preg_match(self::COVERED_NAMES_PATTERN, $method->getDocComment() ?? '')) {
            return false;
        }

        if (null === $classFile = $class->getFileName()) {
            return false;
        }

        if (PackageResolver::isTestFile($callingFile)) {
            return true;
        }

        $callingPackage = PackageResolver::packageOf($callingFile);

        return 'symfony/ai-examples' !== $callingPackage && PackageResolver::packageOf($classFile) !== $callingPackage;
    }
}
