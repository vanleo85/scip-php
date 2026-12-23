<?php

declare(strict_types=1);

namespace ScipPhp;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\Unset_;
use PHPStan\PhpDocParser\Ast\Attribute;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTagValueNode;
use Scip\Occurrence;
use Scip\Relationship;
use Scip\SymbolInformation;
use Scip\SymbolRole;
use Scip\SyntaxKind;
use ScipPhp\Composer\Composer;
use ScipPhp\Parser\DocCommentParser;
use ScipPhp\Parser\PosResolver;
use ScipPhp\Types\Types;

use function array_slice;
use function explode;
use function implode;
use function is_int;
use function is_string;
use function ltrim;
use function str_starts_with;

final class DocIndexer
{
    private readonly DocGenerator $docGenerator;

    private readonly DocCommentParser $docCommentParser;

    /** @var array<non-empty-string, SymbolInformation> */
    public array $symbols;

    /** @var array<non-empty-string, SymbolInformation> */
    public array $extSymbols;

    /** @var list<Occurrence> */
    public array $occurrences;

    public function __construct(
        private readonly Composer $composer,
        private readonly SymbolNamer $namer,
        private readonly Types $types,
    ) {
        $this->docGenerator = new DocGenerator();
        $this->docCommentParser = new DocCommentParser();
        $this->symbols = [];
        $this->extSymbols = [];
        $this->occurrences = [];
    }

    public function index(PosResolver $pos, Node $n): void
    {
        // ------- Definitions -------

        if ($n instanceof ClassConst) {
            foreach ($n->consts as $c) {
                $this->def($pos, $c, $c->name, SyntaxKind::IdentifierConstant);
            }
            return;
        }
        if ($n instanceof ClassLike && $n->name !== null) {
            $this->def($pos, $n, $n->name, SyntaxKind::IdentifierType);
            $name = $this->namer->name($n);
            if ($name === null) {
                return;
            }

            $props = $this->docCommentParser->parseProperties($n);
            foreach ($props as $p) {
                $propName = ltrim($p->propertyName, '$');
                if ($p->propertyName === '' || $propName === '') {
                    continue;
                }
                $symbol = $this->namer->nameProp($name, $propName);
                $this->docDef($n->getDocComment(), '@property', $p, $p->propertyName, $symbol);
            }

            $methods = $this->docCommentParser->parseMethods($n);
            foreach ($methods as $m) {
                if ($m->methodName === '') {
                    continue;
                }
                $symbol = $this->namer->nameMeth($name, $m->methodName);
                $this->docDef($n->getDocComment(), '@method', $m, $m->methodName, $symbol);
            }
            return;
        }
        if ($n instanceof ClassMethod) {
            $this->def($pos, $n, $n->name);
            return;
        }
        if ($n instanceof EnumCase) {
            $this->def($pos, $n, $n->name, SyntaxKind::IdentifierConstant);
            return;
        }
        if ($n instanceof Function_) {
            $this->def($pos, $n, $n->name, SyntaxKind::IdentifierFunctionDefinition);
            return;
        }
        if ($n instanceof Param && $n->var instanceof Variable && is_string($n->var->name)) {
            // Constructor property promotion.
            if ($n->flags !== 0) {
                $p = new PropertyItem($n->var->name, $n->default, $n->getAttributes());
                $prop = new Property($n->flags, [$p], $n->getAttributes(), $n->type, $n->attrGroups);
                $p->setAttribute('parent', $prop);
                $this->def($pos, $p, $n->var, SyntaxKind::IdentifierParameter);
                return;
            }
            $this->def($pos, $n, $n->var, SyntaxKind::IdentifierParameter);
            return;
        }
        if ($n instanceof Property) {
            foreach ($n->props as $p) {
                $this->def($pos, $p, $p->name);
            }
            return;
        }

        // ------- Usages -------

        // Plain assignment: record type of the LHS local.
        if ($n instanceof Assign) {
            $this->types->recordAssign($n);
            return;
        }
        // Other writes: poison affected locals (known-unknown) so no stale/false refs.
        if (
            $n instanceof AssignOp
            || $n instanceof AssignRef
            || $n instanceof PreInc
            || $n instanceof PostInc
            || $n instanceof PreDec
            || $n instanceof PostDec
            || $n instanceof Unset_
            || $n instanceof List_
            || ($n instanceof Foreach_ && $n->byRef)
        ) {
            $this->types->noteOtherWrite($n);
            return;
        }

        if ($n instanceof ClassConstFetch && $n->name instanceof Identifier && $n->name->toString() !== '') {
            $symbol = $this->types->constDef($n->class, $n->name->toString());
            if ($symbol !== null) {
                $this->ref($pos, $symbol, $n->name, SyntaxKind::IdentifierConstant);
            }
            return;
        }
        if (
            ($n instanceof MethodCall || $n instanceof NullsafeMethodCall || $n instanceof StaticCall)
            && $n->name instanceof Identifier
            && $n->name->toString() !== ''
        ) {
            $symbol = $n instanceof StaticCall
                ? $this->types->methDef($n->class, $n->name->toString())
                : $this->types->methDef($n->var, $n->name->toString());
            if ($symbol !== null) {
                $this->ref($pos, $symbol, $n->name);
            }
            return;
        }
        if ($n instanceof Name) {
            if ($n->getAttribute('parent') instanceof Namespace_) {
                return;
            }
            $symbol = $this->types->nameDef($n);
            if ($symbol !== null) {
                $this->ref($pos, $symbol, $n);
            }
            return;
        }
        if (
            ($n instanceof PropertyFetch || $n instanceof NullsafePropertyFetch || $n instanceof StaticPropertyFetch)
            && $n->name instanceof Identifier
            && $n->name->toString() !== ''
        ) {
            $symbol = $n instanceof StaticPropertyFetch
                ? $this->types->propDef($n->class, $n->name->toString())
                : $this->types->propDef($n->var, $n->name->toString());
            if ($symbol !== null) {
                $this->ref($pos, $symbol, $n->name);
            }
            return;
        }
    }

    private function def(
        PosResolver $pos,
        Const_|ClassLike|ClassMethod|EnumCase|Function_|Param|PropertyItem $n,
        Node $posNode,
        int $kind = SyntaxKind::Identifier,
    ): void {
        $symbol = $this->namer->name($n);
        if ($symbol === null) {
            return;
        }
        $doc = $this->docGenerator->create($n);
        $relationships = $this->relationshipsFor($n, $symbol);
        $this->symbols[$symbol] = new SymbolInformation(
            $relationships === []
                ? ['symbol' => $symbol, 'documentation' => $doc]
                : ['symbol' => $symbol, 'documentation' => $doc, 'relationships' => $relationships],
        );
        $this->occurrences[] = new Occurrence([
            'range'        => $pos->pos($posNode),
            'symbol'       => $symbol,
            'symbol_roles' => SymbolRole::Definition,
            'syntax_kind'  => $kind,
        ]);
    }

    /**
     * @param  non-empty-string  $symbol
     * @return list<Relationship>
     */
    private function relationshipsFor(
        Const_|ClassLike|ClassMethod|EnumCase|Function_|Param|PropertyItem $n,
        string $symbol,
    ): array {
        if ($n instanceof ClassLike) {
            return $this->extractRelationships($n);
        }
        if ($n instanceof ClassMethod) {
            return $this->extractMethodRelationships($n);
        }
        return [];
    }

    /**
     * @return list<Relationship>
     */
    private function extractRelationships(ClassLike $n): array
    {
        $relationships = [];
        foreach ($n->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                $traitSymbol = $this->types->nameDef($trait);
                if ($traitSymbol !== null) {
                    $relationships[] = new Relationship([
                        'symbol'            => $traitSymbol,
                        'is_reference'      => true,
                        'is_implementation' => true,
                    ]);
                }
            }
        }
        if ($n instanceof Class_) {
            if ($n->extends !== null) {
                $parentSymbol = $this->types->nameDef($n->extends);
                if ($parentSymbol !== null) {
                    $relationships[] = new Relationship([
                        'symbol'       => $parentSymbol,
                        'is_reference' => true,
                    ]);
                }
            }
            foreach ($n->implements as $interface) {
                $interfaceSymbol = $this->types->nameDef($interface);
                if ($interfaceSymbol !== null) {
                    $relationships[] = new Relationship([
                        'symbol'            => $interfaceSymbol,
                        'is_implementation' => true,
                    ]);
                }
            }
        } elseif ($n instanceof Interface_) {
            foreach ($n->extends as $parentInterface) {
                $parentSymbol = $this->types->nameDef($parentInterface);
                if ($parentSymbol !== null) {
                    $relationships[] = new Relationship([
                        'symbol'       => $parentSymbol,
                        'is_reference' => true,
                    ]);
                }
            }
        }
        return $relationships;
    }

    /**
     * @return list<Relationship>
     */
    private function extractMethodRelationships(ClassMethod $n): array
    {
        $relationships = [];
        $parent = $n->getAttribute('parent');
        if (!($parent instanceof ClassLike)) {
            return $relationships;
        }
        $classSymbol = $this->namer->name($parent);
        if ($classSymbol === null) {
            return $relationships;
        }
        $methodName = $n->name->toString();
        if ($methodName === '') {
            return $relationships;
        }
        foreach ($this->types->getParentMethodSymbols($classSymbol, $methodName) as $parentMethodSymbol) {
            $relationships[] = new Relationship([
                'symbol'            => $parentMethodSymbol,
                'is_implementation' => true,
                'is_reference'      => true,
            ]);
        }
        return $relationships;
    }

    /**
     * @param  non-empty-string  $tagName
     * @param  non-empty-string  $name
     * @param  non-empty-string  $symbol
     */
    private function docDef(
        ?Doc $doc,
        string $tagName,
        PhpDocTagValueNode $node,
        string $name,
        string $symbol,
        int $kind = SyntaxKind::Identifier,
    ): void {
        if ($doc === null) {
            return;
        }

        $startLine = $node->getAttribute(Attribute::START_LINE);
        if (!is_int($startLine)) {
            return;
        }

        $endLine = $node->getAttribute(Attribute::END_LINE);
        if (!is_int($endLine)) {
            return;
        }

        $lines = explode("\n", $doc->getText());
        $relevantLines = array_slice($lines, $startLine - 1, $endLine - $startLine + 1);
        $text = implode("\n", $relevantLines);

        $pos = PosResolver::posInDoc($text, $doc->getStartLine() + $startLine - 2, $tagName, $name);

        $this->occurrences[] = new Occurrence([
            'range'        => $pos,
            'symbol'       => $symbol,
            'symbol_roles' => SymbolRole::Definition,
            'syntax_kind'  => $kind,
        ]);
    }

    /** @param  non-empty-string  $symbol */
    private function ref(
        PosResolver $pos,
        string $symbol,
        Node $posNode,
        int $kind = SyntaxKind::Identifier,
        int $role = SymbolRole::UnspecifiedSymbolRole,
    ): void {
        if (!str_starts_with($symbol, 'local ')) {
            $ident = $this->namer->extractIdent($symbol);
            if ($this->composer->isDependency($ident)) {
                $this->extSymbols[$symbol] = new SymbolInformation([
                    'symbol'        => $symbol,
                    'documentation' => [], // TODO(drj): build hover content
                ]);
            }
        }

        $this->occurrences[] = new Occurrence([
            'range'        => $pos->pos($posNode),
            'symbol'       => $symbol,
            'symbol_roles' => $role,
            'syntax_kind'  => $kind,
        ]);
    }
}
