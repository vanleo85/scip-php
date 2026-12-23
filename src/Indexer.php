<?php

declare(strict_types=1);

namespace ScipPhp;

use Scip\Document;
use Scip\Index;
use Scip\Language;
use Scip\Metadata;
use Scip\PositionEncoding;
use Scip\TextEncoding;
use Scip\ToolInfo;
use ScipPhp\Composer\Composer;
use ScipPhp\Parser\Parser;
use ScipPhp\Types\Types;

use function array_values;
use function str_replace;

final readonly class Indexer
{
    private Metadata $metadata;

    private Parser $parser;

    private Composer $composer;

    private SymbolNamer $namer;

    private Types $types;

    /**
     * @param  non-empty-string        $projectRoot
     * @param  non-empty-string        $version
     * @param  list<non-empty-string>  $args
     */
    public function __construct(
        private string $projectRoot,
        string $version,
        array $args,
    ) {
        $this->metadata = new Metadata([
            'version'                => 1,
            'project_root'           => "file://{$projectRoot}",
            'text_document_encoding' => TextEncoding::UTF8,
            'tool_info'              => new ToolInfo([
                'name'      => 'scip-php',
                'version'   => $version,
                'arguments' => $args,
            ]),
        ]);

        $this->parser = new Parser();
        $this->composer = new Composer($this->projectRoot);
        $this->namer = new SymbolNamer($this->composer);
        $this->types = new Types($this->composer, $this->namer);
    }

    public function index(): Index
    {
        $projectFiles = $this->composer->projectFiles();
        $this->types->collect(...$projectFiles);
        // Local scopes are only for the usage pass; defs must survive this reset.
        $this->types->resetLocalScopes();

        $documents = [];
        $extSymbols = [];
        foreach ($projectFiles as $filename) {
            // spl_object_id of FunctionLike nodes may be reused after AST GC
            // between files, so scopes must start clean for each usage traverse.
            $this->types->resetLocalScopes();
            $indexer = new DocIndexer($this->composer, $this->namer, $this->types);
            $this->parser->traverse($filename, $indexer, $indexer->index(...));
            $documents[] = new Document([
                'language'          => Language::PHP,
                'relative_path'     => str_replace($this->projectRoot . '/', '', $filename),
                'occurrences'       => $indexer->occurrences,
                'symbols'           => array_values($indexer->symbols),
                'position_encoding' => PositionEncoding::UTF8CodeUnitOffsetFromLineStart,
            ]);
            foreach ($indexer->extSymbols as $symbol => $info) {
                $extSymbols[$symbol] = $info;
            }
        }

        return new Index([
            'documents'        => $documents,
            'metadata'         => $this->metadata,
            'external_symbols' => $extSymbols,
        ]);
    }
}
