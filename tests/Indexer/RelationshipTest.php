<?php

declare(strict_types=1);

namespace Tests\Indexer;

use Override;
use PHPUnit\Framework\TestCase;
use ScipPhp\Indexer;

use function str_ends_with;

use const DIRECTORY_SEPARATOR;

final class RelationshipTest extends TestCase
{
    private const string TESTDATA_DIR = __DIR__
        . DIRECTORY_SEPARATOR . 'testdata'
        . DIRECTORY_SEPARATOR . 'relationship-test';

    public function testMethodOverrideEmitsImplementationRelationship(): void
    {
        $index = (new Indexer(self::TESTDATA_DIR, 'test', []))->index();

        $child = $this->findSymbol($index, 'TestData/OverrideChild#process().');
        self::assertNotNull($child, 'OverrideChild#process() must be defined');

        $impls = [];
        $refs = [];
        foreach ($child->getRelationships() as $rel) {
            if ($rel->getIsImplementation()) {
                $impls[] = $rel->getSymbol();
            }
            if ($rel->getIsReference()) {
                $refs[] = $rel->getSymbol();
            }
        }

        self::assertCount(2, $impls);
        self::assertTrue($this->anyEndsWith($impls, 'TestData/OverrideMiddle#process().'));
        self::assertTrue($this->anyEndsWith($impls, 'TestData/OverrideBase#process().'));
        self::assertCount(2, $refs);
    }

    public function testInterfaceMethodImplEmitsImplementationRelationship(): void
    {
        $index = (new Indexer(self::TESTDATA_DIR, 'test', []))->index();

        $run = $this->findSymbol($index, 'TestData/RelationshipTestClass#run().');
        self::assertNotNull($run, 'RelationshipTestClass#run() must be defined');

        $impls = [];
        foreach ($run->getRelationships() as $rel) {
            if ($rel->getIsImplementation()) {
                $impls[] = $rel->getSymbol();
            }
        }

        self::assertCount(1, $impls);
        self::assertTrue($this->anyEndsWith($impls, 'TestData/RelationshipTestInterface#run().'));
    }

    public function testClassImplementsEmitsClassLevelImplementation(): void
    {
        $index = (new Indexer(self::TESTDATA_DIR, 'test', []))->index();

        $class = $this->findSymbol($index, 'TestData/RelationshipTestClass#');
        self::assertNotNull($class);

        $impls = [];
        foreach ($class->getRelationships() as $rel) {
            if ($rel->getIsImplementation()) {
                $impls[] = $rel->getSymbol();
            }
        }

        self::assertTrue($this->anyEndsWith($impls, 'TestData/RelationshipTestInterface#'));
    }

    /** @return list<string> */
    private function allSymbols(object $index): array
    {
        $symbols = [];
        foreach ($index->getDocuments() as $document) {
            foreach ($document->getSymbols() as $symbol) {
                $symbols[] = $symbol->getSymbol();
            }
        }
        return $symbols;
    }

    private function findSymbol(object $index, string $suffix): ?\Scip\SymbolInformation
    {
        foreach ($index->getDocuments() as $document) {
            foreach ($document->getSymbols() as $symbol) {
                if (str_ends_with($symbol->getSymbol(), $suffix)) {
                    return $symbol;
                }
            }
        }
        return null;
    }

    /** @param list<string> $symbols */
    private function anyEndsWith(array $symbols, string $suffix): bool
    {
        foreach ($symbols as $symbol) {
            if (str_ends_with($symbol, $suffix)) {
                return true;
            }
        }
        return false;
    }
}
