<?php

declare(strict_types=1);

namespace ScipPhp\Parser;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Param;
use PHPStan\PhpDocParser\Ast\PhpDoc\MethodTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PropertyTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;

use function count;
use function is_string;

final readonly class DocCommentParser
{
    private PhpDocParser $parser;

    private Lexer $lexer;

    public function __construct()
    {
        $config = new ParserConfig(usedAttributes: ['lines' => true, 'indexes' => true]);
        $this->lexer = new Lexer($config);
        $constExprParser = new ConstExprParser($config);
        $typeParser = new TypeParser($config, $constExprParser);
        $this->parser = new PhpDocParser($config, $typeParser, $constExprParser);
    }

    public function parsePropertyType(Node $node): ?TypeNode
    {
        $doc = $node->getDocComment();
        if ($doc === null) {
            return null;
        }
        $n = $this->parse($doc);
        $tags = $n->getVarTagValues();
        if (count($tags) === 0) {
            return null;
        }
        return $tags[0]->type;
    }

    public function parseReturnType(Node $node): ?TypeNode
    {
        $doc = $node->getDocComment();
        if ($doc === null) {
            return null;
        }
        $n = $this->parse($doc);
        $tags = $n->getReturnTagValues();
        if (count($tags) === 0) {
            return null;
        }
        return $tags[0]->type;
    }

    public function parseParamType(Param $p): ?TypeNode
    {
        if (!$p->var instanceof Variable || !is_string($p->var->name)) {
            return null;
        }
        $want = '$' . $p->var->name;

        // Prefer enclosing FunctionLike doc (standard for @param)
        $fn = $p->getAttribute('parent');
        while ($fn instanceof Node && !$fn instanceof FunctionLike) {
            $fn = $fn->getAttribute('parent');
        }
        foreach ([$fn instanceof FunctionLike ? $fn->getDocComment() : null, $p->getDocComment()] as $doc) {
            if ($doc === null) {
                continue;
            }
            $n = $this->parse($doc);
            foreach ($n->getParamTagValues() as $tag) {
                if ($tag->parameterName === $want) {
                    return $tag->type;
                }
            }
        }
        return null;
    }

    /** @return array<array-key, PropertyTagValueNode> */
    public function parseProperties(Node $node): array
    {
        $doc = $node->getDocComment();
        if ($doc === null) {
            return [];
        }
        $n = $this->parse($doc);
        return [
            ...$n->getPropertyTagValues(),
            ...$n->getPropertyReadTagValues(),
            ...$n->getPropertyWriteTagValues(),
        ];
    }

    /** @return array<array-key, MethodTagValueNode> */
    public function parseMethods(Node $node): array
    {
        $doc = $node->getDocComment();
        if ($doc === null) {
            return [];
        }
        $n = $this->parse($doc);
        return $n->getMethodTagValues();
    }

    private function parse(Doc $doc): PhpDocNode
    {
        $comment = $doc->getText();
        $tokens = $this->lexer->tokenize($comment);
        $iterator = new TokenIterator($tokens);
        return $this->parser->parse($iterator);
    }
}
