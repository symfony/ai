<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Tests\Double\PlatformTestHandler;
use Symfony\Component\Uid\Uuid;

#[TestDox('Tests for the Vectorizer class')]
final class VectorizerTest extends TestCase
{
    /**
     * @param list<int|string> $keys
     */
    #[DataProvider('provideBatchKeys')]
    public function testKeyedDocumentsKeepTheirMatchingVectors(array $keys)
    {
        $documents = [
            new TextDocument('doc-a', 'First content', new Metadata(['source' => 'a'])),
            new TextDocument('doc-b', 'Second content', new Metadata(['source' => 'b', Metadata::KEY_TEXT => 'Existing text'])),
        ];
        $vectors = [new Vector([0.1, 0.2]), new Vector([0.3, 0.4])];
        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small', includeText: true);

        $results = $vectorizer->vectorize(array_combine($keys, $documents));

        $this->assertSame([0, 1], array_keys($results));
        foreach ($documents as $position => $document) {
            $this->assertSame($document->getId(), $results[$position]->getId());
            $this->assertSame($vectors[$position], $results[$position]->getVector());
            $this->assertSame($document->getMetadata(), $results[$position]->getMetadata());
        }
        $this->assertSame('First content', $results[0]->getMetadata()->getText());
        $this->assertSame('Existing text', $results[1]->getMetadata()->getText());
    }

    /**
     * @param list<int|string> $keys
     */
    #[DataProvider('provideBatchKeys')]
    public function testKeyedDocumentsSendAListOfContents(array $keys)
    {
        $documents = [new TextDocument('doc-a', 'First content'), new TextDocument('doc-b', 'Second content')];
        $vectors = [new Vector([0.1, 0.2]), new Vector([0.3, 0.4])];
        $options = ['dimensions' => 2];
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with('text-embedding-3-small', $this->identicalTo(['First content', 'Second content']), $options)
            ->willReturn(new DeferredResult(new PlainConverter(new VectorResult($vectors)), $this->createStub(RawResultInterface::class)));

        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $results = $vectorizer->vectorize(array_combine($keys, $documents), $options);

        $this->assertSame($vectors[0], $results[0]->getVector());
        $this->assertSame($vectors[1], $results[1]->getVector());
    }

    /**
     * @param list<int|string> $keys
     */
    #[DataProvider('provideBatchKeys')]
    public function testKeyedStringsSendAListAfterStringableConversion(array $keys)
    {
        $secondValue = $this->createStub(\Stringable::class);
        $secondValue->method('__toString')->willReturn('Second content');
        $values = array_combine($keys, ['First content', $secondValue]);
        $vectors = [new Vector([0.1, 0.2]), new Vector([0.3, 0.4])];
        $options = ['dimensions' => 2];
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with('text-embedding-3-small', $this->identicalTo(['First content', 'Second content']), $options)
            ->willReturn(new DeferredResult(new PlainConverter(new VectorResult($vectors)), $this->createStub(RawResultInterface::class)));

        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');

        $this->assertSame($vectors, $vectorizer->vectorize($values, $options));
    }

    /**
     * @return iterable<string, array{list<int|string>}>
     */
    public static function provideBatchKeys(): iterable
    {
        yield 'list' => [[0, 1]];
        yield 'filtered' => [[1, 3]];
        yield 'named' => [['first', 'second']];
        yield 'reordered' => [[1, 0]];
    }

    public function testVectorizeDocumentsUsesSingleBatchedInvoke()
    {
        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'First document content', new Metadata(['source' => 'test1'])),
            new TextDocument(Uuid::v4()->toString(), 'Second document content', new Metadata(['source' => 'test2'])),
            new TextDocument(Uuid::v4()->toString(), 'Third document content', new Metadata(['source' => 'test3'])),
        ];

        $vectors = [
            new Vector([0.1, 0.2, 0.3]),
            new Vector([0.4, 0.5, 0.6]),
            new Vector([0.7, 0.8, 0.9]),
        ];

        // All embedding models batch multiple texts into a single API call, so the
        // Vectorizer must invoke the platform exactly once with the full array of contents.
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with(
                $this->equalTo('text-embedding-3-small'),
                $this->equalTo(['First document content', 'Second document content', 'Third document content']),
                $this->equalTo([])
            )
            ->willReturn(new DeferredResult(new PlainConverter(new VectorResult($vectors)), $this->createMock(RawResultInterface::class)));

        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize($documents);

        $this->assertCount(3, $vectorDocuments);

        foreach ($vectorDocuments as $i => $vectorDoc) {
            $this->assertInstanceOf(VectorDocument::class, $vectorDoc);
            $this->assertSame($documents[$i]->getId(), $vectorDoc->getId());
            $this->assertEquals($vectors[$i], $vectorDoc->getVector());
            $this->assertSame($documents[$i]->getMetadata(), $vectorDoc->getMetadata());
        }
    }

    public function testVectorizeDocumentsWithSingleDocument()
    {
        $document = new TextDocument(Uuid::v4()->toString(), 'Single document content', new Metadata(['test' => 'value']));
        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize([$document]);

        $this->assertCount(1, $vectorDocuments);
        $this->assertInstanceOf(VectorDocument::class, $vectorDocuments[0]);
        $this->assertSame($document->getId(), $vectorDocuments[0]->getId());
        $this->assertEquals($vector, $vectorDocuments[0]->getVector());
        $this->assertSame($document->getMetadata(), $vectorDocuments[0]->getMetadata());
    }

    public function testVectorizeEmptyDocumentsArray()
    {
        $platform = PlatformTestHandler::createPlatform(new VectorResult());
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize([]);

        $this->assertSame([], $vectorDocuments);
    }

    public function testVectorizeDocumentsPreservesMetadata()
    {
        $metadata1 = new Metadata(['source' => 'file1.txt', 'author' => 'Alice', 'tags' => ['important']]);
        $metadata2 = new Metadata(['source' => 'file2.txt', 'author' => 'Bob', 'version' => 2]);

        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'Content 1', $metadata1),
            new TextDocument(Uuid::v4()->toString(), 'Content 2', $metadata2),
        ];

        $vectors = [
            new Vector([0.1, 0.2]),
            new Vector([0.3, 0.4]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize($documents);

        $this->assertCount(2, $vectorDocuments);
        $this->assertSame($metadata1, $vectorDocuments[0]->getMetadata());
        $this->assertSame($metadata2, $vectorDocuments[1]->getMetadata());
        $this->assertSame(['source' => 'file1.txt', 'author' => 'Alice', 'tags' => ['important']], $vectorDocuments[0]->getMetadata()->getArrayCopy());
        $this->assertSame(['source' => 'file2.txt', 'author' => 'Bob', 'version' => 2], $vectorDocuments[1]->getMetadata()->getArrayCopy());
    }

    public function testVectorizeDocumentsPreservesDocumentIds()
    {
        $id1 = Uuid::v4()->toString();
        $id2 = Uuid::v4()->toString();
        $id3 = Uuid::v4()->toString();

        $documents = [
            new TextDocument($id1, 'Document 1'),
            new TextDocument($id2, 'Document 2'),
            new TextDocument($id3, 'Document 3'),
        ];

        $vectors = [
            new Vector([0.1]),
            new Vector([0.2]),
            new Vector([0.3]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize($documents);

        $this->assertCount(3, $vectorDocuments);
        $this->assertSame($id1, $vectorDocuments[0]->getId());
        $this->assertSame($id2, $vectorDocuments[1]->getId());
        $this->assertSame($id3, $vectorDocuments[2]->getId());
    }

    #[DataProvider('provideDocumentCounts')]
    public function testVectorizeVariousDocumentCounts(int $count)
    {
        $documents = [];
        $vectors = [];

        for ($i = 0; $i < $count; ++$i) {
            $documents[] = new TextDocument(
                Uuid::v4()->toString(),
                \sprintf('Document %d content', $i),
                new Metadata(['index' => $i])
            );
            $vectors[] = new Vector([$i * 0.1, $i * 0.2, $i * 0.3]);
        }

        $platform = PlatformTestHandler::createPlatform(
            $count > 0 ? new VectorResult($vectors) : new VectorResult()
        );
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize($documents);

        $this->assertCount($count, $vectorDocuments);

        foreach ($vectorDocuments as $i => $vectorDoc) {
            $this->assertInstanceOf(VectorDocument::class, $vectorDoc);
            $this->assertSame($documents[$i]->getId(), $vectorDoc->getId());
            $this->assertEquals($vectors[$i], $vectorDoc->getVector());
            $this->assertSame($documents[$i]->getMetadata(), $vectorDoc->getMetadata());
            $this->assertSame(['index' => $i], $vectorDoc->getMetadata()->getArrayCopy());
        }
    }

    /**
     * @return \Generator<string, array{int}>
     */
    public static function provideDocumentCounts(): \Generator
    {
        yield 'no documents' => [0];
        yield 'single document' => [1];
        yield 'two documents' => [2];
        yield 'three documents' => [3];
    }

    public function testVectorizeDocumentsWithLargeVectors()
    {
        $document = new TextDocument(Uuid::v4()->toString(), 'Test content');

        // Create a large vector with 1536 dimensions (typical for OpenAI embeddings)
        $dimensions = [];
        for ($i = 0; $i < 1536; ++$i) {
            $dimensions[] = $i * 0.001;
        }
        $vector = new Vector($dimensions);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize([$document]);

        $this->assertCount(1, $vectorDocuments);
        $this->assertEquals($vector, $vectorDocuments[0]->getVector());
    }

    public function testVectorizeDocumentsWithSpecialCharacters()
    {
        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'Document with "quotes" and special chars: @#$%'),
            new TextDocument(Uuid::v4()->toString(), "Document with\nnewlines\nand\ttabs"),
            new TextDocument(Uuid::v4()->toString(), 'Document with émojis 🚀 and ünïcödé'),
        ];

        $vectors = [
            new Vector([0.1, 0.2]),
            new Vector([0.3, 0.4]),
            new Vector([0.5, 0.6]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $vectorDocuments = $vectorizer->vectorize($documents);

        $this->assertCount(3, $vectorDocuments);

        foreach ($vectorDocuments as $i => $vectorDoc) {
            $this->assertSame($documents[$i]->getId(), $vectorDoc->getId());
            $this->assertEquals($vectors[$i], $vectorDoc->getVector());
        }
    }

    public function testVectorizeString()
    {
        $text = 'This is a test string to vectorize';
        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($text);

        $this->assertInstanceOf(Vector::class, $result);
        $this->assertEquals($vector, $result);
    }

    public function testVectorizeStringWithSpecialCharacters()
    {
        $text = 'Test with émojis 🚀 and ünïcödé characters';
        $vector = new Vector([0.5, 0.6, 0.7]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($text);

        $this->assertInstanceOf(Vector::class, $result);
        $this->assertEquals($vector, $result);
    }

    public function testVectorizeEmptyString()
    {
        $text = '';
        $vector = new Vector([0.0, 0.0, 0.0]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($text);

        $this->assertInstanceOf(Vector::class, $result);
        $this->assertEquals($vector, $result);
    }

    public function testVectorizeStringThrowsExceptionWhenNoVectorReturned()
    {
        $text = 'Test string';

        $platform = PlatformTestHandler::createPlatform(new VectorResult());
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No vector returned for string vectorization.');

        $vectorizer->vectorize($text);
    }

    public function testVectorizeStringable()
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'This is a Stringable object';
            }
        };

        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($stringable);

        $this->assertInstanceOf(Vector::class, $result);
        $this->assertEquals($vector, $result);
    }

    public function testVectorizeArrayOfStrings()
    {
        $strings = ['First string', 'Second string', 'Third string'];
        $vectors = [
            new Vector([0.1, 0.2, 0.3]),
            new Vector([0.4, 0.5, 0.6]),
            new Vector([0.7, 0.8, 0.9]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($strings);

        $this->assertIsArray($result);
        $this->assertCount(3, $result);
        foreach ($result as $i => $vector) {
            $this->assertInstanceOf(Vector::class, $vector);
            $this->assertEquals($vectors[$i], $vector);
        }
    }

    public function testVectorizeArrayOfStringables()
    {
        $stringables = [
            new class implements \Stringable {
                public function __toString(): string
                {
                    return 'First Stringable';
                }
            },
            new class implements \Stringable {
                public function __toString(): string
                {
                    return 'Second Stringable';
                }
            },
        ];

        $vectors = [
            new Vector([0.1, 0.2]),
            new Vector([0.3, 0.4]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($stringables);

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        foreach ($result as $i => $vector) {
            $this->assertInstanceOf(Vector::class, $vector);
            $this->assertEquals($vectors[$i], $vector);
        }
    }

    public function testVectorizeArrayOfMixedStringsAndStringables()
    {
        $values = [
            'Regular string',
            new class implements \Stringable {
                public function __toString(): string
                {
                    return 'Stringable object';
                }
            },
            'Another string',
        ];

        $vectors = [
            new Vector([0.1, 0.2]),
            new Vector([0.3, 0.4]),
            new Vector([0.5, 0.6]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($values);

        $this->assertIsArray($result);
        $this->assertCount(3, $result);
        foreach ($result as $i => $vector) {
            $this->assertInstanceOf(Vector::class, $vector);
            $this->assertEquals($vectors[$i], $vector);
        }
    }

    public function testVectorizeTextDocumentsPassesOptionsToInvoke()
    {
        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'Test document', new Metadata(['source' => 'test'])),
        ];

        $vector = new Vector([0.1, 0.2, 0.3]);
        $options = ['max_tokens' => 1000, 'temperature' => 0.5];

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($documents, $options);

        $this->assertCount(1, $result);
        $this->assertEquals($vector, $result[0]->getVector());
    }

    public function testVectorizeTextDocumentsWithEmptyOptions()
    {
        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'Test document'),
        ];

        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($documents);

        $this->assertCount(1, $result);
        $this->assertEquals($vector, $result[0]->getVector());
    }

    public function testVectorizeStringPassesOptionsToInvoke()
    {
        $text = 'Test string';
        $vector = new Vector([0.1, 0.2, 0.3]);
        $options = ['temperature' => 0.7, 'max_tokens' => 500];

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with(
                $this->equalTo('text-embedding-3-small'),
                $this->equalTo($text),
                $this->equalTo($options)
            )
            ->willReturn(new DeferredResult(new PlainConverter(new VectorResult([$vector])), $this->createMock(RawResultInterface::class)));

        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($text, $options);

        $this->assertEquals($vector, $result);
    }

    public function testVectorizeStringWithEmptyOptions()
    {
        $text = 'Test string';
        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with(
                $this->equalTo('text-embedding-3-small'),
                $this->equalTo($text),
                $this->equalTo([])
            )
            ->willReturn(new DeferredResult(new PlainConverter(new VectorResult([$vector])), $this->createMock(RawResultInterface::class)));

        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($text);

        $this->assertEquals($vector, $result);
    }

    public function testVectorizeDocumentDoesNotIncludeTextByDefault()
    {
        $document = new TextDocument(Uuid::v4()->toString(), 'Test content', new Metadata(['source' => 'test']));
        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($document);

        $this->assertInstanceOf(VectorDocument::class, $result);
        $this->assertFalse($result->getMetadata()->hasText());
        $this->assertSame(['source' => 'test'], $result->getMetadata()->getArrayCopy());
    }

    public function testVectorizeDocumentsDoesNotIncludeTextByDefault()
    {
        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'First content', new Metadata(['source' => 'test1'])),
            new TextDocument(Uuid::v4()->toString(), 'Second content', new Metadata(['source' => 'test2'])),
        ];

        $vectors = [
            new Vector([0.1, 0.2]),
            new Vector([0.3, 0.4]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small');
        $result = $vectorizer->vectorize($documents);

        $this->assertCount(2, $result);
        $this->assertFalse($result[0]->getMetadata()->hasText());
        $this->assertFalse($result[1]->getMetadata()->hasText());
        $this->assertSame(['source' => 'test1'], $result[0]->getMetadata()->getArrayCopy());
        $this->assertSame(['source' => 'test2'], $result[1]->getMetadata()->getArrayCopy());
    }

    public function testVectorizeDocumentIncludesTextWhenEnabled()
    {
        $document = new TextDocument(Uuid::v4()->toString(), 'Test content', new Metadata(['source' => 'test']));
        $vector = new Vector([0.1, 0.2, 0.3]);

        $platform = PlatformTestHandler::createPlatform(new VectorResult([$vector]));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small', new NullLogger(), true);
        $result = $vectorizer->vectorize($document);

        $this->assertInstanceOf(VectorDocument::class, $result);
        $this->assertTrue($result->getMetadata()->hasText());
        $this->assertSame('Test content', $result->getMetadata()->getText());
    }

    public function testVectorizeDocumentsIncludesTextWhenEnabled()
    {
        $documents = [
            new TextDocument(Uuid::v4()->toString(), 'First content', new Metadata(['source' => 'test1'])),
            new TextDocument(Uuid::v4()->toString(), 'Second content', new Metadata(['source' => 'test2'])),
        ];

        $vectors = [
            new Vector([0.1, 0.2]),
            new Vector([0.3, 0.4]),
        ];

        $platform = PlatformTestHandler::createPlatform(new VectorResult($vectors));
        $vectorizer = new Vectorizer($platform, 'text-embedding-3-small', new NullLogger(), true);
        $result = $vectorizer->vectorize($documents);

        $this->assertCount(2, $result);
        $this->assertTrue($result[0]->getMetadata()->hasText());
        $this->assertTrue($result[1]->getMetadata()->hasText());
        $this->assertSame('First content', $result[0]->getMetadata()->getText());
        $this->assertSame('Second content', $result[1]->getMetadata()->getText());
    }
}
