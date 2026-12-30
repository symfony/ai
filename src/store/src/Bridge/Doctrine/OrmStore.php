<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\AI\Platform\Vector\VectorInterface;
use Symfony\AI\Store\Bridge\Doctrine\Dbal\Metric;
use Symfony\AI\Store\Bridge\Doctrine\Dbal\Types\VectorType;
use Symfony\AI\Store\Bridge\Doctrine\Mapping\EmbeddingMapping;
use Symfony\AI\Store\Bridge\Doctrine\Orm\Query\VectorDistance;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;

/**
 * Keeps the vectors in the #[Embedding] field of an entity, and returns entities when queried.
 *
 * It writes vectors only to existing entities, and never creates or deletes entities.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class OrmStore implements StoreInterface
{
    /** @use SimilarQueryTrait<EntityVectorDocument> */
    use SimilarQueryTrait;

    // The uuid input syntax of Postgres, keep in sync with Symfony\AI\Store\Bridge\Postgres\Store::UUID_PATTERN
    private const UUID_PATTERN = '/^(\{)?[0-9a-f]{4}(?:-?[0-9a-f]{4}){7}(?(1)\})$/iD';

    private ?EmbeddingMapping $mapping = null;

    /**
     * @param class-string $entityClass
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $entityClass,
        private readonly Metric $metric = Metric::Cosine,
    ) {
    }

    /**
     * Sets the vectors on existing entities, ignoring the document metadata, and flushes the whole entity manager.
     *
     * @throws InvalidArgumentException when there is no entity with the id of a document
     */
    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        if ([] === $documents) {
            return;
        }

        foreach ($documents as $document) {
            $entity = $document instanceof EntityVectorDocument && $document->getEntity() instanceof $this->entityClass && $this->entityManager->contains($document->getEntity())
                ? $document->getEntity()
                : $this->findEntity($document->getId());
            $this->mapping()->setVector($this->entityManager, $entity, $document->getVector());
        }

        $this->entityManager->flush();
    }

    /**
     * Clears the vectors of the given entities, leaving the entities in place, and flushes the whole entity manager.
     *
     * @throws InvalidArgumentException when there is no entity with one of the ids
     */
    public function remove(string|array $ids, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if (\is_string($ids)) {
            $ids = [$ids];
        }

        if ([] === $ids) {
            return;
        }

        foreach ($ids as $id) {
            $this->mapping()->setVector($this->entityManager, $this->findEntity($id), null);
        }

        $this->entityManager->flush();
    }

    /**
     * Clears the vectors of every entity with a bulk update, so managed entities keep theirs until refreshed.
     */
    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->entityManager->createQueryBuilder()
            ->update($this->entityClass, 'e')
            ->set($this->vectorField(), 'NULL')
            ->getQuery()
            ->execute();
    }

    /**
     * Counts the entities that have a vector.
     */
    public function count(): int
    {
        return max(0, (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e)')
            ->from($this->entityClass, 'e')
            ->where($this->vectorField().' IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult());
    }

    /**
     * Returns null as well for an entity without a vector.
     *
     * @param array{includeText?: bool} $options "includeText" set to false skips building the text of the document
     */
    public function find(string $id, array $options = []): ?EntityVectorDocument
    {
        if (!$this->isIdentifier($id)) {
            return null;
        }

        $entity = $this->entityManager->find($this->entityClass, $id);

        if (null === $entity) {
            return null;
        }

        try {
            // the entity manager returns a lazy entity as is, and its vector is read without triggering its loading
            $this->entityManager->initializeObject($entity);
        } catch (EntityNotFoundException) {
            return null;
        }

        $vector = $this->classMetadata()->getFieldValue($entity, $this->mapping()->getRequiredVectorField());

        if (!$vector instanceof VectorInterface) {
            return null;
        }

        return $this->createDocument($entity, $vector, $options);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{
     *     limit?: positive-int,
     *     maxScore?: float,
     *     where?: string,
     *     params?: array<string, mixed>,
     *     paramTypes?: array<string, ParameterType|ArrayParameterType|string|int>,
     *     includeText?: bool,
     * } $options "where" is a DQL condition on the entity as "e", with "params" bound by name; the "vector" parameter is reserved;
     *            "includeText" set to false skips building the text of the hits
     *
     * @return list<EntityVectorDocument>
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        if ($query instanceof SimilarQuery) {
            return $this->querySimilar($query, $options);
        }

        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        $configuration = $this->entityManager->getConfiguration();
        if (null === $configuration->getCustomNumericFunction(VectorDistance::NAME)) {
            $configuration->addCustomNumericFunction(VectorDistance::NAME, VectorDistance::class);
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->addSelect(\sprintf("%s(%s, :vector, '%s') AS score", VectorDistance::NAME, $this->vectorField(), $this->metric->value))
            ->from($this->entityClass, 'e')
            ->where($this->vectorField().' IS NOT NULL')
            ->orderBy('score', 'ASC')
            ->setMaxResults($options['limit'] ?? 5)
            ->setParameter('vector', $query->getVector(), VectorType::NAME);

        if (isset($options['where'])) {
            $queryBuilder->andWhere($options['where']);
        }

        foreach ($options['params'] ?? [] as $name => $value) {
            if ('vector' === ltrim((string) $name, ':')) {
                throw new InvalidArgumentException('The "vector" parameter is the vector of the query, give your parameter another name.');
            }

            $queryBuilder->setParameter($name, $value, $options['paramTypes'][$name] ?? null);
        }

        /** @var list<array{0: object, score: float|string}> $rows */
        $rows = $queryBuilder->getQuery()->getResult();

        $metadata = $this->classMetadata();

        $documents = [];
        foreach ($rows as $row) {
            $score = (float) $row['score'];

            // Rows come ordered by distance, so filtering after the limit equals filtering before it
            if (isset($options['maxScore']) && $score > $options['maxScore']) {
                break;
            }

            $entity = $row[0];
            /** @var VectorInterface $vector */
            $vector = $metadata->getFieldValue($entity, $this->mapping()->getRequiredVectorField());

            $documents[] = $this->createDocument($entity, $vector, $options, $score);
        }

        return $documents;
    }

    /**
     * @param array{includeText?: bool} $options
     */
    private function createDocument(object $entity, VectorInterface $vector, array $options, ?float $score = null): EntityVectorDocument
    {
        $metadata = $this->classMetadata();

        return new EntityVectorDocument(
            entity: $entity,
            id: $this->identifierAsString($metadata->getIdentifierValues($entity)[$metadata->getSingleIdentifierFieldName()]),
            vector: $vector,
            metadata: new Metadata(($options['includeText'] ?? true) ? [Metadata::KEY_TEXT => $this->mapping()->getContent($entity)] : []),
            score: $score,
        );
    }

    /**
     * Checked before querying, since Postgres aborts the current transaction on an id its column type can't hold.
     */
    private function isIdentifier(string $id): bool
    {
        $metadata = $this->classMetadata();
        $typeName = $metadata->getTypeOfField($metadata->getSingleIdentifierFieldName());

        // the identifier is an association
        if (null === $typeName) {
            return true;
        }

        $type = Type::getType($typeName);
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();

        try {
            $type->convertToDatabaseValue($id, $platform);
        } catch (ConversionException) {
            return false;
        }

        $isPostgres = $platform instanceof PostgreSQLPlatform;

        if ($type instanceof GuidType) {
            return !$isPostgres || 1 === preg_match(self::UUID_PATTERN, $id);
        }

        $maxOnPostgres = match (true) {
            $type instanceof SmallIntType => 0x7FFF,
            $type instanceof IntegerType => 0x7FFFFFFF,
            $type instanceof BigIntType => \PHP_INT_MAX,
            default => null,
        };

        if (null === $maxOnPostgres) {
            return true;
        }

        // an integer is bound with a cast, which would turn "5abc" into 5
        if (1 !== preg_match('/^(?:0|-?[1-9]\d*)$/D', $id)) {
            return false;
        }

        return !$isPostgres || false !== filter_var($id, \FILTER_VALIDATE_INT, ['options' => ['min_range' => -$maxOnPostgres - 1, 'max_range' => $maxOnPostgres]]);
    }

    private function findEntity(int|string $id): object
    {
        $entity = $this->entityManager->find($this->entityClass, $id);

        if (null === $entity) {
            throw new InvalidArgumentException(\sprintf('There is no "%s" entity with the id "%s".', $this->entityClass, $id));
        }

        return $entity;
    }

    private function identifierAsString(mixed $identifier): string
    {
        if ($identifier instanceof \Stringable || \is_scalar($identifier)) {
            return (string) $identifier;
        }

        throw new InvalidArgumentException(\sprintf('Cannot use a "%s" identifier as a document id, it is neither scalar nor stringable.', get_debug_type($identifier)));
    }

    private function vectorField(): string
    {
        return 'e.'.$this->mapping()->getRequiredVectorField();
    }

    private function mapping(): EmbeddingMapping
    {
        if (null !== $this->mapping) {
            return $this->mapping;
        }

        $metadata = $this->classMetadata();
        $mapping = EmbeddingMapping::fromClassMetadata($metadata);

        if (null === $mapping) {
            throw new InvalidArgumentException(\sprintf('Entity "%s" has no #[Embedding] attribute.', $this->entityClass));
        }

        if ($metadata->isIdentifierComposite) {
            throw new InvalidArgumentException(\sprintf('Entity "%s" has a composite identifier, the store needs a single one as document id.', $this->entityClass));
        }

        return $this->mapping = $mapping;
    }

    /**
     * @return ClassMetadata<object>
     */
    private function classMetadata(): ClassMetadata
    {
        return $this->entityManager->getClassMetadata($this->entityClass);
    }
}
