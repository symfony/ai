<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Doctrine\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Doctrine\Dbal\Metric;
use Symfony\AI\Store\Bridge\Doctrine\EntityEmbedder;
use Symfony\AI\Store\Bridge\Doctrine\EntityIndexer;
use Symfony\AI\Store\Bridge\Doctrine\EntityVectorDocument;
use Symfony\AI\Store\Bridge\Doctrine\OrmStore;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Article;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Genre;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\KeywordVectorizer;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Memo;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Note;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Novel;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Translation;
use Symfony\AI\Store\Bridge\Doctrine\Tests\Fixtures\Untracked;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\Retriever;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class OrmStoreTest extends TestCase
{
    use SqliteEntityManagerTrait;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = $this->createEntityManager();
    }

    public function testAddsAVectorToTheEntityWithTheDocumentId()
    {
        [$article] = $this->persist(new Article('Cats'));

        $this->store()->add(new VectorDocument($article->getId(), new Vector([0.25, 0.5, 0.75])));

        $this->assertSame([0.25, 0.5, 0.75], $article->getEmbedding()?->getData());
        $this->assertSame('[0.25,0.5,0.75]', $this->storedVector($article));
    }

    public function testAddsTheVectorOfAnEntityDocumentToItsEntity()
    {
        [$article] = $this->persist(new Article('Cats'));

        $this->store()->add([new EntityVectorDocument($article, 'ignored', new Vector([1.0, 0.0, 0.0]))]);

        $this->assertSame('[1,0,0]', $this->storedVector($article));
    }

    public function testAddsTheVectorOfAnEntityDocumentWithADetachedEntity()
    {
        [$article] = $this->persist(new Article('Cats'));
        $this->entityManager->clear();

        $this->store()->add(new EntityVectorDocument($article, (string) $article->getId(), new Vector([1.0, 0.0, 0.0])));

        $this->assertSame('[1,0,0]', $this->storedVector($article));
    }

    public function testAddsTheVectorOfAnEntityDocumentOfAnotherClassToTheEntityWithItsId()
    {
        [$article] = $this->persist(new Article('Cats'));
        [$note] = $this->persist(new Note('Dogs'));

        $this->store()->add(new EntityVectorDocument($note, (string) $article->getId(), new Vector([1.0, 0.0, 0.0])));

        $this->assertSame('[1,0,0]', $this->storedVector($article));
        $this->assertNull($note->getEmbedding());
    }

    public function testRefusesAVectorWithoutEntity()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no "'.Article::class.'" entity with the id "42".');

        $this->store()->add(new VectorDocument(42, new Vector([1.0, 0.0, 0.0])));
    }

    public function testAddsVectorsByObjectIdentifier()
    {
        [$note] = $this->persist(new Note('Cats'));

        $this->store(Note::class)->add(new VectorDocument((string) $note->getId(), new Vector([1.0, 0.0, 0.0])));

        $this->assertSame(1, $this->store(Note::class)->count());
    }

    public function testRemovesTheVectorButKeepsTheEntity()
    {
        [$cats, $dogs] = $this->persist(new Article('Cats'), new Article('Dogs'));
        $this->embed($cats, $dogs);

        $this->store()->remove((string) $cats->getId());

        $this->assertNull($this->storedVector($cats));
        $this->assertNotNull($this->storedVector($dogs));
        $this->assertSame(2, $this->countArticles());
    }

    public function testRemoveRejectsOptions()
    {
        [$cats] = $this->persist(new Article('Cats'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $this->store()->remove((string) $cats->getId(), ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $this->store()->clear(['foo' => 'bar']);
    }

    public function testWritesTheVectorOfAnEntityWithExplicitChangeTracking()
    {
        [$memo] = $this->persist(new Memo('Cats'));
        $connection = $this->entityManager->getConnection();

        $this->store(Memo::class)->add(new VectorDocument($memo->getId(), new Vector([1.0, 0.0, 0.0])));
        $this->assertSame('[1,0,0]', $connection->fetchOne('SELECT embedding FROM memo WHERE id = ?', [$memo->getId()]));

        $this->store(Memo::class)->remove((string) $memo->getId());
        $this->assertNull($connection->fetchOne('SELECT embedding FROM memo WHERE id = ?', [$memo->getId()]));
    }

    public function testClearsEveryVectorButKeepsTheEntities()
    {
        [$cats, $dogs] = $this->persist(new Article('Cats'), new Article('Dogs'));
        $this->embed($cats, $dogs);

        $this->store()->clear();

        $this->assertSame(0, $this->store()->count());
        $this->assertSame(2, $this->countArticles());
    }

    public function testCountsOnlyEntitiesWithAVector()
    {
        [$cats] = $this->persist(new Article('Cats'), new Article('Dogs'));

        $this->assertCount(0, $this->store());

        $this->embed($cats);

        $this->assertCount(1, $this->store());
    }

    public function testRanksEntitiesByDistance()
    {
        $this->embed(...$this->persist(new Article('Fish'), new Article('Cats'), new Article('Cats and dogs')));

        $documents = $this->store()->query(new VectorQuery((new KeywordVectorizer())->vectorFor('cat')));

        $this->assertSame(['Cats', 'Cats and dogs', 'Fish'], $this->titles($documents));
        $this->assertLessThan($documents[1]->getScore(), $documents[0]->getScore());
    }

    public function testRanksWithTheConfiguredMetric()
    {
        $this->embed(...$this->persist(new Article('Cats cats cats'), new Article('Cats')));

        $documents = $this->store(metric: Metric::Euclidean)->query(new VectorQuery((new KeywordVectorizer())->vectorFor('cat')));

        $this->assertSame(['Cats', 'Cats cats cats'], $this->titles($documents));
        $this->assertEqualsWithDelta(0.0, $documents[0]->getScore(), 0.0001);
        $this->assertEqualsWithDelta(2.0, $documents[1]->getScore(), 0.0001);
    }

    public function testLimitsTheNumberOfEntities()
    {
        $this->embed(...$this->persist(new Article('Cats'), new Article('Dogs'), new Article('Fish')));

        $this->assertCount(2, $this->store()->query(new VectorQuery(new Vector([1.0, 0.0, 0.0])), ['limit' => 2]));
    }

    public function testLeavesOutEntitiesBeyondTheMaxScore()
    {
        $this->embed(...$this->persist(new Article('Cats'), new Article('Dogs')));

        $documents = $this->store()->query(new VectorQuery((new KeywordVectorizer())->vectorFor('cat')), ['maxScore' => 0.5]);

        $this->assertSame(['Cats'], $this->titles($documents));
    }

    public function testFiltersWithADqlCondition()
    {
        $this->embed(...$this->persist(new Article('Cats', views: 3), new Article('Cats and dogs', views: 30), new Article('Dogs', views: 300)));

        $documents = $this->store()->query(new VectorQuery((new KeywordVectorizer())->vectorFor('cat')), [
            'where' => 'e.views BETWEEN :min AND :max',
            'params' => ['min' => 10, 'max' => 1000],
        ]);

        $this->assertSame(['Cats and dogs', 'Dogs'], $this->titles($documents));
    }

    public function testBindsAParameterWithItsType()
    {
        [$cats, $dogs] = $this->persist(new Note('Cats'), new Note('Dogs'));
        $this->embed($cats, $dogs);

        $documents = $this->store(Note::class)->query(new VectorQuery((new KeywordVectorizer())->vectorFor('cat')), [
            'where' => 'e.id != :self',
            'params' => ['self' => $cats->getId()],
            'paramTypes' => ['self' => UlidType::NAME],
        ]);

        $this->assertSame([$dogs], \array_map(static fn (EntityVectorDocument $document): object => $document->getEntity(), [...$documents]));
    }

    #[TestWith(['vector'])]
    #[TestWith([':vector'])]
    public function testRefusesAParameterNamedLikeTheVector(string $name)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "vector" parameter is the vector of the query');

        $this->store()->query(new VectorQuery(new Vector([1.0, 0.0, 0.0])), ['params' => [$name => 1]]);
    }

    public function testSkipsEntitiesWithoutVector()
    {
        [$cats] = $this->persist(new Article('Cats'), new Article('Dogs'));
        $this->embed($cats);

        $documents = $this->store()->query(new VectorQuery((new KeywordVectorizer())->vectorFor('dog')));

        $this->assertSame(['Cats'], $this->titles($documents));
    }

    public function testDescribesTheEntityByItsEmbeddedContent()
    {
        [$article] = $this->persist(new Article('Cats', 'All about cats.'));
        $this->embed($article);

        $document = $this->store()->query(new VectorQuery(new Vector([1.0, 0.0, 0.0])))[0];

        $this->assertSame((string) $article->getId(), $document->getId());
        $this->assertSame("Cats\nAll about cats.", $document->getMetadata()->getText());
        $this->assertSame([2.01, 0.01, 0.01], $document->getVector()->getData());
    }

    /**
     * @param array{includeText?: bool} $options
     */
    #[TestWith([[], true])]
    #[TestWith([['includeText' => true], true])]
    #[TestWith([['includeText' => false], false])]
    public function testLoadsTheAssociationsOfTheTextOnlyWhenIncluded(array $options, bool $includeText)
    {
        $novel = new Novel('Cats');
        $novel->addGenre($genre = new Genre('Fantasy'));
        $this->persist($genre, $novel);
        $this->embed($novel);
        $this->entityManager->clear();

        $document = $this->store(Novel::class)->query(new VectorQuery((new KeywordVectorizer())->vectorFor('cat')), $options)[0];

        $genres = $this->entityManager->getClassMetadata(Novel::class)->getFieldValue($document->getEntity(), 'genres');
        $this->assertInstanceOf(PersistentCollection::class, $genres);
        $this->assertSame($includeText, $genres->isInitialized());
        $this->assertSame($includeText ? 'Cats Fantasy' : null, $document->getMetadata()->getText());
    }

    public function testAnswersATextQueryThroughTheRetriever()
    {
        $this->embed(...$this->persist(new Article('Dogs'), new Article('Fish')));

        $documents = iterator_to_array((new Retriever($this->store(), new KeywordVectorizer()))->retrieve('fish'), false);

        $this->assertSame(['Fish', 'Dogs'], $this->titles($documents));
    }

    public function testFindsTheDocumentOfAnEntity()
    {
        [$article] = $this->persist(new Article('Cats'));
        $this->store()->add(new VectorDocument($article->getId(), new Vector([0.25, 0.5, 0.75])));

        $document = $this->store()->find((string) $article->getId());

        $this->assertInstanceOf(EntityVectorDocument::class, $document);
        $this->assertSame($article, $document->getEntity());
        $this->assertSame((string) $article->getId(), $document->getId());
        $this->assertSame([0.25, 0.5, 0.75], $document->getVector()->getData());
        $this->assertSame('Cats', $document->getMetadata()->getText());
    }

    public function testFindsTheDocumentOfAnEntityWithoutItsText()
    {
        [$article] = $this->persist(new Article('Cats'));
        $this->embed($article);

        $document = $this->store()->find((string) $article->getId(), ['includeText' => false]);

        $this->assertInstanceOf(EntityVectorDocument::class, $document);
        $this->assertNull($document->getMetadata()->getText());
    }

    public function testFindsNothingForAnUnknownEntity()
    {
        $this->assertNull($this->store()->find('42'));
    }

    public function testFindsNothingForAnIdItsTypeCannotConvert()
    {
        $this->assertNull($this->store(Note::class)->find('not-a-ulid'));
    }

    public function testFindsNothingForAnIdThatOnlyStartsWithAnInteger()
    {
        [$article] = $this->persist(new Article('Cats'));
        $this->embed($article);

        $this->assertNull($this->store()->find($article->getId().'abc'));
    }

    public function testFindsAnEntityWhoseIdIsOutOfTheRangeOfPostgres()
    {
        [$article] = $this->persist(new Article('Cats'));
        $this->embed($article);
        $this->entityManager->getConnection()->executeStatement('UPDATE article SET id = 3000000000');
        $this->entityManager->clear();

        $this->assertSame('3000000000', $this->store()->find('3000000000')?->getId());
    }

    public function testFindsAnEntityThatIsNotLoadedYet()
    {
        [$article] = $this->persist(new Article('Cats'));
        $this->embed($article);
        $this->entityManager->clear();
        $this->entityManager->getReference(Article::class, $article->getId());

        $this->assertNotNull($this->store()->find((string) $article->getId()));
    }

    public function testFindsNothingForAReferenceToAnUnknownEntity()
    {
        $this->entityManager->getReference(Article::class, 42);

        $this->assertNull($this->store()->find('42'));
    }

    public function testFindsNothingForAnEntityWithoutVector()
    {
        [$article] = $this->persist(new Article('Cats'));

        $this->assertNull($this->store()->find((string) $article->getId()));
    }

    public function testFindsTheEntitiesSimilarToAnEntity()
    {
        $articles = $this->persist(new Article('Cats'), new Article('Fish'), new Article('Cats and dogs'));
        $this->embed(...$articles);

        $documents = $this->store()->query(new SimilarQuery((string) $articles[0]->getId()), ['limit' => 1]);

        $this->assertSame(['Cats and dogs'], $this->titles($documents));
    }

    public function testOnlyAnswersVectorQueries()
    {
        $this->assertTrue($this->store()->supports(VectorQuery::class));
        $this->assertTrue($this->store()->supports(SimilarQuery::class));
        $this->assertFalse($this->store()->supports(TextQuery::class));
    }

    public function testRefusesAQueryItCannotAnswer()
    {
        $this->expectException(UnsupportedQueryTypeException::class);

        $this->store()->query(new TextQuery('cats'));
    }

    public function testRefusesAnEntityWithoutEmbedding()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store(Untracked::class)->count();
    }

    public function testRefusesAnEntityWithACompositeIdentifier()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Entity "%s" has a composite identifier, the store needs a single one as document id.', Translation::class));

        $this->store(Translation::class)->query(new VectorQuery(new Vector([1.0, 0.0, 0.0])));
    }

    /**
     * @param class-string $class
     */
    private function store(string $class = Article::class, Metric $metric = Metric::Cosine): OrmStore
    {
        return new OrmStore($this->entityManager, $class, $metric);
    }

    /**
     * @template T of object
     *
     * @param T ...$entities
     *
     * @return list<T>
     */
    private function persist(object ...$entities): array
    {
        foreach ($entities as $entity) {
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();

        return array_values($entities);
    }

    private function embed(object ...$entities): void
    {
        (new EntityIndexer($this->entityManager, new EntityEmbedder(new KeywordVectorizer())))->index($entities);
    }

    private function storedVector(Article $article): mixed
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT embedding FROM article WHERE id = ?', [$article->getId()]);
    }

    private function countArticles(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM article');
    }

    /**
     * @param iterable<mixed> $documents
     *
     * @return list<string>
     */
    private function titles(iterable $documents): array
    {
        $titles = [];
        foreach ($documents as $document) {
            $this->assertInstanceOf(EntityVectorDocument::class, $document);
            $entity = $document->getEntity();
            $this->assertInstanceOf(Article::class, $entity);
            $titles[] = $entity->getTitle();
        }

        return $titles;
    }
}
