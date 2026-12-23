<?php

declare(strict_types=1);

namespace ScipPhp\Types;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Unset_;
use ScipPhp\Composer\Composer;
use ScipPhp\Parser\DocCommentParser;
use ScipPhp\Parser\Parser;
use ScipPhp\Parser\PosResolver;
use ScipPhp\SymbolNamer;
use ScipPhp\Types\Internal\CompositeType;
use ScipPhp\Types\Internal\IterableType;
use ScipPhp\Types\Internal\NamedType;
use ScipPhp\Types\Internal\Scope;
use ScipPhp\Types\Internal\Type;
use ScipPhp\Types\Internal\TypeParser;

use function array_key_exists;
use function in_array;
use function is_string;
use function ltrim;
use function spl_object_id;
use function strtolower;

final class Types
{
    private readonly Parser $parser;

    private readonly TypeParser $typeParser;

    private readonly DocCommentParser $docCommentParser;

    /** @var array<non-empty-string, list<non-empty-string>> */
    private array $uppers;

    /** @var array<non-empty-string, ?Type> */
    private array $defs;

    /** @var array<non-empty-string, true> */
    private array $seenDepFiles;

    /** @var array<int, Scope> keyed by spl_object_id(FunctionLike)|0 for top-level */
    private array $scopes;

    public function __construct(
        private readonly Composer $composer,
        private readonly SymbolNamer $namer,
    ) {
        $this->parser = new Parser();
        $this->typeParser = new TypeParser($namer);
        $this->docCommentParser = new DocCommentParser();
        $this->uppers = [];
        $this->defs = [];
        $this->seenDepFiles = [];
        $this->scopes = [];
    }

    /** @return ?non-empty-string */
    public function nameDef(Name $n): ?string
    {
        if (in_array(strtolower($n->toString()), ['null', 'true', 'false'], true)) {
            return null;
        }
        $type = $this->type($n);
        return $type?->flatten()[0] ?? null;
    }

    /**
     * @param  non-empty-string  $const
     * @return ?non-empty-string
     */
    public function constDef(Expr|Name $x, string $const): ?string
    {
        if ($const === 'class') {
            return null;
        }
        $type = $this->type($x);
        if ($type === null) {
            return null;
        }
        return $this->findDef(
            $x,
            $type->flatten(),
            fn(string $t): string => $this->namer->nameConst($t, $const),
        );
    }

    /**
     * @param  non-empty-string  $prop
     * @return ?non-empty-string
     */
    public function propDef(Expr|Name $x, string $prop): ?string
    {
        $type = $this->type($x);
        if ($type === null) {
            return null;
        }
        return $this->findDef(
            $x,
            $type->flatten(),
            fn(string $t): string => $this->namer->nameProp($t, $prop),
        );
    }

    /**
     * @param  non-empty-string  $meth
     * @return ?non-empty-string
     */
    public function methDef(Expr|Name $x, string $meth): ?string
    {
        $type = $this->type($x);
        if ($type === null) {
            return null;
        }
        return $this->findDef(
            $x,
            $type->flatten(),
            fn(string $t): string => $this->namer->nameMeth($t, $meth),
        );
    }

    /**
     * Parent method symbols that the given method overrides or implements.
     *
     * @param  non-empty-string  $classSymbol
     * @param  non-empty-string  $methodName
     * @return list<non-empty-string>
     */
    public function getParentMethodSymbols(string $classSymbol, string $methodName): array
    {
        $parentMethods = [];
        $uppers = $this->uppers[$classSymbol] ?? [];
        foreach ($uppers as $parentSymbol) {
            $parentMethodSymbol = $this->namer->nameMeth($parentSymbol, $methodName);
            if (array_key_exists($parentMethodSymbol, $this->defs)) {
                $parentMethods[] = $parentMethodSymbol;
            }
            foreach ($this->getParentMethodSymbols($parentSymbol, $methodName) as $gpMethod) {
                if (!in_array($gpMethod, $parentMethods, true)) {
                    $parentMethods[] = $gpMethod;
                }
            }
        }
        return $parentMethods;
    }

    /**
     * Record the type of a plain `=` assignment to a local variable.
     * Destructuring LHS (List_/Array_) poisons every nested Variable target.
     */
    public function recordAssign(Assign $n): void
    {
        if ($n->var instanceof List_ || $n->var instanceof Array_) {
            $scope = $this->scopeFor($n);
            foreach ($this->writeTargetNames($n->var) as $name) {
                $scope->remove($name);
            }
            return;
        }
        if (!$n->var instanceof Variable || !is_string($n->var->name)) {
            return;
        }
        $scope = $this->scopeFor($n);
        $scope->set($n->var->name, $this->type($n->expr));
    }

    /**
     * Poison locals written without a recoverable type:
     * AssignOp (+= ??=), AssignRef (=&), ++/--, unset(), list() destructuring.
     * Poison = Scope::remove (set name to null), never a real unset.
     */
    public function noteOtherWrite(Node $n): void
    {
        $scope = $this->scopeFor($n);
        foreach ($this->writeTargetNames($n) as $name) {
            $scope->remove($name);
        }
    }

    /**
     * Clear per-function local scopes. Call between files AND between the
     * collectDefs pass and the usage pass: spl_object_id may be reused after
     * AST nodes are GC'd. `defs` is NOT cleared.
     */
    public function resetLocalScopes(): void
    {
        $this->scopes = [];
    }

    private function type(Expr|Name $x): ?Type
    {
        if ($x instanceof ArrayDimFetch) {
            $iterType = $this->type($x->var);
            if ($iterType instanceof IterableType) {
                $key = null;
                if ($x->dim instanceof String_ || $x->dim instanceof Int_) {
                    $key = $x->dim->value;
                }
                return $iterType->valueType($key);
            }
        }

        if ($x instanceof Assign) {
            return $this->type($x->expr);
        }

        if ($x instanceof BinaryOp && $x->getOperatorSigil() === '??') {
            $leftType = $this->type($x->left);
            $rightType = $this->type($x->right);
            return new CompositeType($leftType, $rightType);
        }

        if ($x instanceof Clone_) {
            return $this->type($x->expr);
        }

        if ($x instanceof FuncCall && $x->name instanceof Name && $x->name->toString() !== '') {
            $name = $this->namer->name($x->name);
            if ($name === null) {
                return null;
            }
            return $this->defs[$name] ?? null;
        }

        if ($x instanceof Match_) {
            $types = [];
            foreach ($x->arms as $a) {
                $types[] = $this->type($a->body);
            }
            return new CompositeType(...$types);
        }

        if (
            ($x instanceof MethodCall || $x instanceof NullsafeMethodCall || $x instanceof StaticCall)
            && $x->name instanceof Identifier
            && $x->name->toString() !== ''
        ) {
            $type = $x instanceof StaticCall
                ? $this->type($x->class)
                : $this->type($x->var);
            return $this->findDefType(
                $type,
                $x,
                fn(string $t): string => $this->namer->nameMeth($t, $x->name->toString()),
            );
        }

        if ($x instanceof New_) {
            if ($x->class instanceof Class_) {
                $name = $this->namer->name($x->class);
                if ($name === null) {
                    return null;
                }
                return new NamedType($name);
            }
            return $this->type($x->class);
        }

        if ($x instanceof Name) {
            $n = $this->namer->name($x);
            if ($n === null) {
                return null;
            }
            return new NamedType($n);
        }

        if (
            ($x instanceof PropertyFetch || $x instanceof NullsafePropertyFetch || $x instanceof StaticPropertyFetch)
            && $x->name instanceof Identifier
            && $x->name->toString() !== ''
        ) {
            $type = $x instanceof StaticPropertyFetch
                ? $this->type($x->class)
                : $this->type($x->var);
            return $this->findDefType(
                $type,
                $x,
                fn(string $t): string => $this->namer->nameProp($t, $x->name->toString()),
            );
        }

        if ($x instanceof Ternary) {
            $elseType = $this->type($x->else);
            if ($x->if !== null) {
                $ifType = $this->type($x->if);
                return new CompositeType($ifType, $elseType);
            }
            $condType = $this->type($x->cond);
            return new CompositeType($condType, $elseType);
        }

        if ($x instanceof Variable) {
            if ($x->name === 'this') {
                $name = $this->namer->nameNearestClassLike($x);
                if ($name === null) {
                    return null;
                }
                return new NamedType($name);
            }
            if (is_string($x->name)) {
                $scope = $this->scopeFor($x);
                if ($scope->has($x->name)) {
                    // null = poisoned/known-unknown, do NOT fall through.
                    return $scope->get($x->name);
                }
                $paramType = $this->paramTypeFor($x);
                if ($paramType !== null) {
                    return $paramType;
                }
                $fromForeach = $this->foreachValueType($x);
                if ($fromForeach !== null) {
                    return $fromForeach;
                }
            }
        }

        return null;
    }

    private function paramTypeFor(Variable $x): ?Type
    {
        if (!is_string($x->name)) {
            return null;
        }
        $fn = $this->nearestFunctionLike($x);
        if ($fn === null) {
            return null;
        }
        foreach ($fn->getParams() as $p) {
            if (!$p->var instanceof Variable || $p->var->name !== $x->name) {
                continue;
            }
            // PHPDoc refines broad natives (array → list<ClassF>, object → ClassF)
            $doc = $this->docCommentParser->parseParamType($p);
            $fromDoc = $this->typeParser->parseDoc($fn, $doc);
            if ($fromDoc !== null) {
                return $fromDoc;
            }
            return $this->typeParser->parse($p->type);
        }
        return null;
    }

    private function foreachValueType(Variable $x): ?Type
    {
        $p = $x->getAttribute('parent');
        while ($p instanceof Node) {
            if ($p instanceof Foreach_) {
                $valueVar = $p->valueVar;
                $match = ($valueVar instanceof Variable && is_string($valueVar->name) && $valueVar->name === $x->name)
                    || $valueVar === $x;
                if ($match) {
                    // foreach ($x as $x): the iterable is the same variable —
                    // type($p->expr) would re-enter here and recurse forever.
                    if (
                        $p->expr instanceof Variable
                        && is_string($p->expr->name)
                        && $p->expr->name === $x->name
                    ) {
                        return null;
                    }
                    return $this->iterableTypeOf($p->expr)?->valueType(null);
                }
            }
            if ($p instanceof FunctionLike) {
                return null;
            }
            $p = $p->getAttribute('parent');
        }
        return null;
    }

    private function iterableTypeOf(Expr $expr): ?IterableType
    {
        $t = $this->type($expr);
        if ($t instanceof IterableType) {
            return $t;
        }
        if ($t === null) {
            return null;
        }
        foreach ($t->flatten() as $name) {
            $stored = $this->defs[$name] ?? null;
            if ($stored instanceof IterableType) {
                return $stored;
            }
        }
        return null;
    }

    private function scopeFor(Node $n): Scope
    {
        $fn = $this->nearestFunctionLike($n);
        $key = $fn === null ? 0 : spl_object_id($fn);
        if (!isset($this->scopes[$key])) {
            $this->scopes[$key] = new Scope();
        }
        return $this->scopes[$key];
    }

    private function nearestFunctionLike(Node $n): ?FunctionLike
    {
        $p = $n;
        while ($p instanceof Node) {
            if ($p instanceof FunctionLike) {
                return $p;
            }
            $p = $p->getAttribute('parent');
        }
        return null;
    }

    /** @return list<string> */
    private function writeTargetNames(Node $n): array
    {
        $vars = [];

        // AssignOp/AssignRef/Inc/Dec: only a plain Variable is rebound;
        // $obj->prop += 1 does not change $obj's type.
        if (
            $n instanceof AssignOp
            || $n instanceof AssignRef
            || $n instanceof PreInc
            || $n instanceof PostInc
            || $n instanceof PreDec
            || $n instanceof PostDec
        ) {
            if ($n->var instanceof Variable && is_string($n->var->name)) {
                $vars[] = $n->var->name;
            }
            return $vars;
        }

        if ($n instanceof Unset_) {
            foreach ($n->vars as $v) {
                if ($v instanceof Variable && is_string($v->name)) {
                    $vars[] = $v->name;
                }
            }
            return $vars;
        }

        // list($a, $b) / [$a, &$b] destructuring targets (nested lists too).
        if ($n instanceof List_ || $n instanceof Array_) {
            foreach ($n->items as $item) {
                if ($item === null) {
                    continue;
                }
                if ($item->value instanceof Variable && is_string($item->value->name)) {
                    $vars[] = $item->value->name;
                    continue;
                }
                if ($item->value instanceof List_ || $item->value instanceof Array_) {
                    foreach ($this->writeTargetNames($item->value) as $nested) {
                        $vars[] = $nested;
                    }
                }
            }
            return $vars;
        }

        // foreach ($items as &$ref): the ref is rebound by the loop body.
        if ($n instanceof Foreach_ && $n->byRef) {
            $valueVar = $n->valueVar;
            if ($valueVar instanceof Variable && is_string($valueVar->name)) {
                $vars[] = $valueVar->name;
            } elseif ($valueVar instanceof List_ || $valueVar instanceof Array_) {
                foreach ($this->writeTargetNames($valueVar) as $nested) {
                    $vars[] = $nested;
                }
            }
            return $vars;
        }

        return $vars;
    }

    /** @param  callable(non-empty-string): non-empty-string  $name */
    private function findDefType(?Type $t, Expr|Name $x, callable $name): ?Type
    {
        if ($t === null) {
            return null;
        }
        $name = $this->findDef($x, $t->flatten(), $name);
        if ($name === null) {
            return null;
        }
        return $this->defs[$name] ?? null;
    }

    /**
     * @param  list<non-empty-string>                        $types
     * @param  callable(non-empty-string): non-empty-string  $name
     * @return ?non-empty-string
     */
    private function findDef(Expr|Name $x, array $types, callable $name): ?string
    {
        foreach ($types as $t) {
            $c = $name($t);
            if (array_key_exists($c, $this->defs)) {
                return $c;
            }
        }
        foreach ($types as $t) {
            $uppers = $this->uppers[$t] ?? [];
            $c = $this->findDef($x, $uppers, $name);
            if ($c !== null) {
                return $c;
            }
        }
        foreach ($types as $t) {
            $ident = $this->namer->extractIdent($t);
            if (!$this->composer->isDependency($ident)) {
                continue;
            }
            $f = $this->composer->findFile($ident);
            if ($f === null) {
                continue;
            }
            if (isset($this->seenDepFiles[$f])) {
                return null;
            }
            $this->parser->traverse($f, $this, $this->collectDefs(...));
            $this->seenDepFiles[$f] = true;
            $type = $this->type($x);
            if ($type !== null) {
                return $this->findDef($x, $type->flatten(), $name);
            }
        }
        return null;
    }

    /** @param  non-empty-string  $filenames */
    public function collect(string ...$filenames): void
    {
        foreach ($filenames as $f) {
            $this->parser->traverse($f, $this, $this->collectDefs(...));
        }
    }

    private function collectDefs(PosResolver $pos, Node $n): void // phpcs:ignore
    {
        if ($n instanceof ClassConst) {
            foreach ($n->consts as $c) {
                $name = $this->namer->name($c);
                if ($name !== null) {
                    $this->defs[$name] = null;
                }
            }
        } elseif ($n instanceof ClassLike) {
            $this->collectUppers($n);
            $name = $this->namer->name($n);
            if ($name !== null) {
                $this->defs[$name] = new NamedType($name);
            }
        } elseif ($n instanceof EnumCase) {
            $name = $this->namer->name($n);
            if ($name !== null) {
                $this->defs[$name] = null;
            }
        } elseif ($n instanceof FunctionLike) {
            $name = $this->namer->name($n);
            if ($name !== null) {
                $type = $this->typeParser->parse($n->getReturnType());
                if ($type === null) {
                    $t = $this->docCommentParser->parseReturnType($n);
                    $type = $this->typeParser->parseDoc($n, $t);
                }
                $this->defs[$name] = $type;
            }
        } elseif ($n instanceof Param && $n->var instanceof Variable && is_string($n->var->name)) {
            // Constructor property promotion.
            if ($n->flags !== 0) {
                $p = new PropertyItem($n->var->name, $n->default, $n->getAttributes());
                $name = $this->namer->name($p);
                if ($name !== null) {
                    $type = $this->typeParser->parse($n->type);
                    $this->defs[$name] = $type;
                }
            }
        } elseif ($n instanceof Property) {
            foreach ($n->props as $p) {
                $name = $this->namer->name($p);
                if ($name === null) {
                    continue;
                }

                $type = $this->typeParser->parse($n->type);
                if ($type === null) {
                    $t = $this->docCommentParser->parsePropertyType($n);
                    $type = $this->typeParser->parseDoc($n, $t);
                }
                $this->defs[$name] = $type;
            }
        }
    }

    private function collectUppers(ClassLike $c): void
    {
        $name = $this->namer->name($c);
        if ($name === null) {
            return;
        }

        foreach ($c->getTraitUses() as $use) {
            foreach ($use->traits as $t) {
                $this->addUpper($name, $t);
            }
        }
        if ($c instanceof Class_) {
            if ($c->extends !== null) {
                $this->addUpper($name, $c->extends);
            }
            foreach ($c->implements as $i) {
                $this->addUpper($name, $i);
            }
        } elseif ($c instanceof Interface_) {
            foreach ($c->extends as $i) {
                $this->addUpper($name, $i);
            }
        }

        $props = $this->docCommentParser->parseProperties($c);
        foreach ($props as $p) {
            $propName = ltrim($p->propertyName, '$');
            if ($propName === '') {
                continue;
            }
            $propName = $this->namer->nameProp($name, $propName);
            $type = $this->typeParser->parseDoc($c, $p->type);
            $this->defs[$propName] = $type;
        }

        $methods = $this->docCommentParser->parseMethods($c);
        foreach ($methods as $m) {
            if ($m->methodName === '') {
                continue;
            }
            $methName = $this->namer->nameMeth($name, $m->methodName);
            $type = $this->typeParser->parseDoc($c, $m->returnType);
            $this->defs[$methName] = $type;
        }
    }

    /** @param  non-empty-string  $c */
    private function addUpper(string $c, Name $upper): void
    {
        $name = $this->namer->name($upper);
        if ($name === null) {
            return;
        }
        if (!isset($this->uppers[$c])) {
            $this->uppers[$c] = [];
        }
        $this->uppers[$c][] = $name;
        $this->defs[$name] = new NamedType($name);
    }
}
