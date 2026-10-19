<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests\Document\Loader;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\Loader\RstLoader;

/**
 * @author Mohamed Senoussi <lesfootix@gmail.com>
 */
final class RstLoaderTest extends TestCase
{
    public function testSplitsSectionsAtHeadings()
    {
        $content = <<<'RST'
            Controllers
            ===========

            A controller is a PHP function.

            The Request Object
            ------------------

            Type-hint the Request argument.
            RST;

        $this->assertSame(['Controllers', 'The Request Object'], $this->titles($content));
    }

    public function testSplitsSectionsOfContentWithWindowsLineEndings()
    {
        $content = "Controllers\r\n===========\r\n\r\nA controller is a PHP function.\r\n\r\nThe Request Object\r\n------------------\r\n\r\nType-hint the Request argument.\r\n";

        $this->assertSame(['Controllers', 'The Request Object'], $this->titles($content));
    }

    public function testNormalizesWindowsLineEndingsInSectionText()
    {
        $documents = iterator_to_array((new RstLoader())->loadContent("Controllers\r\n===========\r\n\r\nA controller is a PHP function.", 'controller.rst'), false);

        $this->assertCount(1, $documents);
        $this->assertSame("Controllers\n===========\n\nA controller is a PHP function.", $documents[0]->getContent());
    }

    #[TestWith(['Архитектура'])]
    #[TestWith(['Ångström'])]
    #[TestWith(['Książką'])]
    public function testKeepsMultibyteCharactersContainingTheNextLineByte(string $title)
    {
        $content = $title."\n===========\n\nText about ".$title.'.';
        $documents = iterator_to_array((new RstLoader())->loadContent($content, 'multibyte.rst'), false);

        $this->assertCount(1, $documents);
        $this->assertSame($title, $documents[0]->getMetadata()->getTitle());
        $this->assertSame($content, $documents[0]->getContent());
    }

    public function testIgnoresIndentedLinesInLiteralBlocks()
    {
        $content = <<<'RST'
            Controllers
            ===========

            A controller can be a class::

                class LuckyController
                {
                    public function number(): Response
                    {
                        return new Response('42');
                    }
                }

            The Request Object
            ------------------

            Type-hint the Request argument.
            RST;

        $this->assertSame(['Controllers', 'The Request Object'], $this->titles($content));
    }

    /**
     * @return list<string|null>
     */
    private function titles(string $content): array
    {
        return array_map(
            static fn (EmbeddableDocumentInterface $document): ?string => $document->getMetadata()->getTitle(),
            iterator_to_array((new RstLoader())->loadContent($content, 'controller.rst'), false),
        );
    }
}
