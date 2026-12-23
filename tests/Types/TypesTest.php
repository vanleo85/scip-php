<?php

declare(strict_types=1);

namespace Tests\Types;

use Override;
use PhpParser\Node;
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
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\FindingVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ScipPhp\Composer\Composer;
use ScipPhp\File\Reader;
use ScipPhp\SymbolNamer;
use ScipPhp\Types\Internal\NamedType;
use ScipPhp\Types\Internal\Scope;
use ScipPhp\Types\Types;

use function str_ends_with;

use const DIRECTORY_SEPARATOR;

final class TypesTest extends TestCase
{
    private const string TESTDATA_DIR = __DIR__
        . DIRECTORY_SEPARATOR . 'testdata'
        . DIRECTORY_SEPARATOR . 'scip-php-test';

    private Parser $parser;

    /** @var array<non-empty-string, array<array-key, Stmt>> */
    private array $stmts;

    private Types $types;

    private SymbolNamer $namer;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->stmts = [];

        $composer = new Composer(self::TESTDATA_DIR);
        $namer = new SymbolNamer($composer);

        $this->namer = $namer;
        $this->types = new Types($composer, $namer);
        $this->types->collect(...$composer->projectFiles());
    }

    public function testNameDefs(): void
    {
        $this->assertName('ClassA.php', 'ClassB', 9, 'TestData/ClassB#');
        $this->assertName('ClassA.php', 'null', 24, null);
        $this->assertName('ClassA.php', 'ClassB', 28, 'TestData/ClassB#');
        $this->assertName('ClassA.php', 'EnumG', 35, 'TestData/EnumG#');
        $this->assertName('ClassA.php', 'ClassF', 43, 'TestData/ClassF#');
        $this->assertName('ClassA.php', 'ClassF', 44, 'TestData/ClassF#');
        $this->assertName('ClassA.php', 'ClassF', 49, 'TestData/ClassF#');
        $this->assertName('ClassA.php', 'ClassF', 50, 'TestData/ClassF#');
        $this->assertName('ClassA.php', 'PHP_MAJOR_VERSION', 60, 'PHP_MAJOR_VERSION.');

        $this->assertName('ClassB.php', 'ClassC', 11, 'TestData/ClassC#');
        $this->assertName('ClassB.php', 'ClassD', 15, 'TestData/ClassD#');
        $this->assertName('ClassB.php', 'ClassF', 15, 'TestData/ClassF#');
        $this->assertName('ClassB.php', 'self', 17, 'TestData/ClassB#');

        $this->assertName('ClassC.php', 'TraitE', 9, 'TestData/TraitE#');
        $this->assertName('ClassC.php', 'ClassB', 13, 'TestData/ClassB#');
        $this->assertName('ClassC.php', 'ClassD', 13, 'TestData/ClassD#');
        $this->assertName('ClassC.php', 'ClassB', 15, 'TestData/ClassB#');
        $this->assertName('ClassC.php', 'ClassD', 15, 'TestData/ClassD#');

        $this->assertName('ClassD.php', 'ClassA', 7, 'TestData/ClassA#');
        $this->assertName('ClassD.php', 'ClassF', 11, 'TestData/ClassF#');

        $this->assertName('ClassF.php', 'strlen', 7, 'strlen().');
        $this->assertName('ClassF.php', 'EnumG', 13, 'TestData/EnumG#');
        $this->assertName('ClassF.php', 'ClassA', 15, 'TestData/ClassA#');
        $this->assertName('ClassF.php', 'ClassA', 22, 'TestData/ClassA#');
        $this->assertName('ClassF.php', 'strlen', 19, 'strlen().');
        $this->assertName('ClassF.php', 'self', 24, 'TestData/ClassF#');

        $this->assertName('ClassH.php', 'Exception', 7, 'Exception#');
        $this->assertName('ClassH.php', 'Exception', 9, 'Exception#');
        $this->assertName('ClassH.php', 'parent', 14, 'Exception#');
        $this->assertName('ClassH.php', 'fun2', 19, 'TestData4/fun2().');
        $this->assertName('ClassH.php', 'fun2', 20, 'fun2().');

        $this->assertName('TraitE.php', 'ClassI', 7, 'Test/Dep/ClassI#');
        $this->assertName('TraitE.php', 'ClassJ', 8, 'Test/Dep2/ClassJ#');
        $this->assertName('TraitE.php', 'ClassK', 9, 'TestData5/ClassK#');
        $this->assertName('TraitE.php', 'ClassI', 25, 'Test/Dep/ClassI#');
        $this->assertName('TraitE.php', 'ClassJ', 26, 'Test/Dep2/ClassJ#');
        $this->assertName('TraitE.php', 'ClassK', 26, 'TestData5/ClassK#');
        $this->assertName('TraitE.php', 'count', 32, 'count().');
        $this->assertName('TraitE.php', 'true', 31, null);
        $this->assertName('TraitE.php', 'false', 34, null);
    }

    public function testConstDefs(): void
    {
        $this->assertConstFetch('ClassA.php', 'B1', 28, 'TestData/ClassB#B1.');
        $this->assertConstFetch('ClassA.php', 'B1', 29, 'TestData/ClassB#B1.');
        $this->assertConstFetch('ClassA.php', 'I1', 25, 'Test/Dep/ClassI#I1.');
        $this->assertConstFetch('ClassA.php', 'G1', 34, 'TestData/EnumG#G1.');
        $this->assertConstFetch('ClassA.php', 'G2', 35, 'TestData/EnumG#G2.');
        $this->assertConstFetch('TraitE.php', 'I1', 25, 'Test/Dep/ClassI#I1.');
        $this->assertConstFetch('TraitE.php', 'I1', 26, 'Test/Dep/ClassI#I1.');
        $this->assertConstFetch('TraitE.php', 'J1', 26, 'Test/Dep2/ClassJ#J1.');
        $this->assertConstFetch('TraitE.php', 'K1', 26, 'TestData5/ClassK#K1.');

        $this->assertConstFetch('ClassB.php', 'J0', 22, 'TestData/ClassJ#J0.');
        $this->assertConstFetch('ClassB.php', 'J1', 23, 'TestData3/ClassJ#J1.');
        $this->assertConstFetch('ClassB.php', 'J2', 24, 'TestData2/ClassJ#J2.');
        $this->assertConstFetch('ClassB.php', 'J3', 25, 'ClassJ#J3.');
    }

    public function testMethDefs(): void
    {
        $this->assertMethCall('ClassA.php', 'a1', 23, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassA.php', 'i1', 24, 'Test/Dep/ClassI#i1().');
        $this->assertMethCall('ClassA.php', 'b1', 25, 'TestData/ClassB#b1().');
        $this->assertMethCall('ClassA.php', 'c1', 27, 'TestData/ClassC#c1().');
        $this->assertMethCall('ClassA.php', 'f1', 27, 'TestData/ClassF#f1().');
        $this->assertMethCall('ClassA.php', 'c1', 42, 'TestData/ClassC#c1().');
        $this->assertMethCall('ClassA.php', 'a1', 43, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassA.php', 'f2', 43, 'TestData/ClassF#f2().');
        $this->assertMethCall('ClassA.php', 'a1', 44, 'TestData/ClassA#a1().');

        $this->assertMethCall('ClassB.php', 'b2', 26, null);

        $this->assertMethCall('ClassK.php', 'a1', 27, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'b1', 28, 'TestData/ClassB#b1().');
        $this->assertMethCall('ClassK.php', 'c1', 29, 'TestData/ClassC#c1().');
        $this->assertMethCall('ClassK.php', 'f1', 29, 'TestData/ClassF#f1().');
        $this->assertMethCall('ClassK.php', 'h1', 30, 'TestData/ClassH#h1().');
        $this->assertMethCall('ClassK.php', 'a1', 31, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'b2', 32, 'TestData/ClassB#b2().');
        $this->assertMethCall('ClassK.php', 'a1', 33, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'e1', 34, 'TestData/TraitE#e1().');
        $this->assertMethCall('ClassK.php', 'a1', 35, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'a1', 36, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'a1', 37, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'b2', 38, 'TestData/ClassB#b2().');
        $this->assertMethCall('ClassK.php', 'a1', 39, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'b2', 40, 'TestData/ClassB#b2().');
        $this->assertMethCall('ClassK.php', 'a1', 41, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'a1', 42, 'TestData/ClassA#a1().');
        $this->assertMethCall('ClassK.php', 'b2', 43, 'TestData/ClassB#b2().');

        $this->assertMethCall('ClassH.php', '__construct', 14, 'Exception#__construct().');
        $this->assertMethCall('ClassH.php', 'f2', 19, 'ClassF#f2().');
        $this->assertMethCall('ClassH.php', 'a2', 19, 'ClassA#a2().');
        $this->assertMethCall('ClassH.php', 'getCode', 20, 'Exception#getCode().');
        $this->assertMethCall('ClassH.php', 'a2', 20, 'ClassA#a2().');

        $this->assertMethCall('ClassH.php', 'a1', 69, 'ClassA#a1().');
        $this->assertMethCall('ClassH.php', 'b2', 70, 'ClassB#b2().');
        $this->assertMethCall('ClassH.php', 'a1', 71, 'ClassA#a1().');
        $this->assertMethCall('ClassH.php', 'b2', 72, 'ClassB#b2().');
        $this->assertMethCall('ClassH.php', 'j3', 78, 'ClassJ#j3().');
        $this->assertMethCall('ClassH.php', 'j1', 78, 'ClassJ#j1().');
        $this->assertMethCall('ClassH.php', 'b2', 78, 'ClassB#b2().');
    }

    public function testPropDefs(): void
    {
        $this->assertPropFetch('ClassA.php', 'a1', 15, 'TestData/ClassA#$a1.');
        $this->assertPropFetch('ClassA.php', 'b1', 15, 'TestData/ClassB#$b1.');
        $this->assertPropFetch('ClassA.php', 'c2', 15, 'TestData/ClassC#$c2.');
        $this->assertPropFetch('ClassA.php', 'b2', 15, 'TestData/ClassB#$b2.');
        $this->assertPropFetch('ClassA.php', 'e1', 16, 'TestData/TraitE#$e1.');
        $this->assertPropFetch('ClassA.php', 'd1', 17, 'TestData/ClassD#$d1.');
        $this->assertPropFetch('ClassA.php', 'f1', 17, 'TestData/ClassF#$f1.');
        $this->assertPropFetch('ClassA.php', 'a1', 18, 'TestData/ClassA#$a1.');
        $this->assertPropFetch('ClassA.php', 'b1', 18, 'TestData/ClassB#$b1.');
        $this->assertPropFetch('ClassA.php', 'c2', 18, 'TestData/ClassC#$c2.');
        $this->assertPropFetch('ClassA.php', 'a2', 18, 'TestData/ClassA#$a2.');
        $this->assertPropFetch('ClassA.php', 'i1', 24, 'Test/Dep/ClassI#$i1.');
        $this->assertPropFetch('ClassA.php', 'c1', 41, 'TestData/ClassC#$c1.');
        $this->assertPropFetch('ClassA.php', 'z1', 47, 'TestData/anon-class-447#$z1.');
        $this->assertPropFetch('ClassA.php', 'z1', 45, 'TestData/anon-class-447#$z1.');
        $this->assertPropFetch('ClassA.php', 'f1', 49, 'TestData/ClassF#$f1.');
        $this->assertPropFetch('ClassA.php', 'f1', 50, 'TestData/ClassF#$f1.');
        $this->assertPropFetch('ClassA.php', 'b1', 51, 'TestData/ClassB#$b1.');
        $this->assertPropFetch('ClassA.php', 'b1', 52, 'TestData/ClassB#$b1.');
        $this->assertPropFetch('ClassA.php', 'c1', 53, 'TestData/ClassC#$c1.');
        $this->assertPropFetch('ClassA.php', 'c1', 54, 'TestData/ClassC#$c1.');
        $this->assertPropFetch('ClassA.php', 'b2', 58, 'TestData/ClassB#$b2.');
        $this->assertPropFetch('ClassA.php', 'c1', 62, 'TestData/ClassC#$c1.');

        $this->assertPropFetch('ClassB.php', 'b1', 17, 'TestData/ClassB#$b1.');
        $this->assertPropFetch('ClassB.php', 'c2', 17, 'TestData/ClassC#$c2.');
        $this->assertPropFetch('ClassB.php', 'd2', 17, 'TestData/ClassD#$d2.');

        $this->assertPropFetch('ClassK.php', 'd1', 29, 'TestData/ClassD#$d1.');

        $this->assertPropFetch('TraitE.php', 'e2', 20, 'TestData/TraitE#$e2.');
        $this->assertPropFetch('TraitE.php', 'i1', 20, 'Test/Dep/ClassI#$i1.');
    }

    /**
     * @param  non-empty-string  $filename
     * @param  non-empty-string  $name
     * @param  ?non-empty-string  $def
     */
    public function testGetParentMethodSymbols(): void
    {
        $child = $this->findClassSymbol('OverrideChild');
        $middle = $this->findClassSymbol('OverrideMiddle');
        $impl = $this->findClassSymbol('RelationshipTestClass');
        self::assertNotNull($child);
        self::assertNotNull($middle);
        self::assertNotNull($impl);

        $parents = $this->types->getParentMethodSymbols($child, 'process');
        self::assertCount(2, $parents);
        $joined = implode(' ', $parents);
        self::assertStringContainsString('OverrideMiddle#process', $joined);
        self::assertStringContainsString('OverrideBase#process', $joined);

        $middleParents = $this->types->getParentMethodSymbols($middle, 'process');
        self::assertCount(1, $middleParents);
        self::assertStringContainsString('OverrideBase#process', $middleParents[0]);

        self::assertCount(0, $this->types->getParentMethodSymbols($child, 'nonExistentMethod'));

        $iface = $this->types->getParentMethodSymbols($impl, 'run');
        self::assertCount(1, $iface);
        self::assertStringContainsString('RelationshipTestInterface#run', $iface[0]);
    }

    public function testPropertyHookDoesNotThrowAndNamesGetSet(): void
    {
        $hooks = $this->findNodes(
            'PropertyHookSample.php',
            static fn (Node $n): bool => $n instanceof \PhpParser\Node\PropertyHook,
        );
        self::assertCount(2, $hooks);

        $suffixes = [];
        foreach ($hooks as $hook) {
            $symbol = $this->namer->name($hook);
            self::assertNotNull($symbol, 'PropertyHook must be named');
            self::assertStringContainsString('#$isNotification.', $symbol);
            self::assertStringEndsWith('().', $symbol);
            $suffixes[] = $symbol;
        }

        $joined = implode(' ', $suffixes);
        self::assertStringContainsString('.get().', $joined);
        self::assertStringContainsString('.set().', $joined);

        // collect() over the fixture must not throw LogicException
        $defs = $this->typeDefs();
        $foundClass = false;
        foreach (array_keys($defs) as $key) {
            if (str_ends_with((string) $key, 'TestData/PropertyHookSample#')) {
                $foundClass = true;
                break;
            }
        }
        self::assertTrue($foundClass, 'PropertyHookSample class must be in defs');
    }

    public function testLocalVarFromNew(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 12, 'TestData/ClassF#f1().');
    }

    public function testLocalVarFromStaticCall(): void
    {
        // ClassF::f2(): ClassA → $a->a1()
        $this->assertLocalMethCall('LocalVars.php', 'a1', 18, 'TestData/ClassA#a1().');
    }

    public function testLocalVarFromNewNullsafe(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 24, 'TestData/ClassF#f1().');
    }

    public function testLocalVarUnknownStaysNull(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 30, null);
    }

    public function testLocalVarScopeDoesNotLeakAcrossFunctions(): void
    {
        // assignNew binds $f in its own scope only; assignUnknown must not see ClassF
        $this->assertLocalMethCall('LocalVars.php', 'f1', 30, null);
        // first() binds $f; second() has neither assignment nor param → must stay null
        $this->types->resetLocalScopes();
        $this->assertLocalMethCall('ScopeLeak.php', 'f1', 12, 'TestData/ClassF#f1().');
        $this->types->resetLocalScopes();
        $this->assertLocalMethCall('ScopeLeak.php', 'f1', 17, null);
    }

    public function testResetLocalScopesClearsEnvironment(): void
    {
        $this->types->resetLocalScopes();
        $this->assertLocalMethCall('LocalVars.php', 'f1', 12, 'TestData/ClassF#f1().');

        $recorded = false;
        foreach ($this->localScopes() as $scope) {
            if ($scope->has('f')) {
                $recorded = true;
                break;
            }
        }
        self::assertTrue($recorded, 'name "f" must be recorded before reset');

        $this->types->resetLocalScopes();
        self::assertSame([], $this->localScopes(), 'reset must drop every recorded name');
        foreach ($this->localScopes() as $scope) {
            self::assertFalse($scope->has('f'), 'recorded name must be gone after reset');
        }
    }

    public function testScopeRemoveIsPoisonNotUnset(): void
    {
        $scope = new Scope();
        $scope->set('x', new NamedType('TestData/ClassF#'));
        $scope->remove('x');
        self::assertTrue($scope->has('x'), 'remove() must keep the key (known-unknown)');
        self::assertNull($scope->get('x'));
        self::assertFalse((new Scope())->has('x'));
    }

    public function testAssignOpPoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 12, null);
    }

    public function testAssignRefPoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 18, null);
    }

    public function testUnsetPoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 24, null);
    }

    public function testIncPoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 30, null);
    }

    public function testLocalVarFromNativeParam(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 35, 'TestData/ClassF#f1().');
    }

    public function testLocalVarFromDocParam(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 43, 'TestData/ClassF#f1().');
    }

    public function testLocalVarUntypedParamStaysNull(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 48, null);
    }

    public function testLocalVarFromForeachParam(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 57, 'TestData/ClassF#f1().');
    }

    public function testLocalVarFromForeachProperty(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 74, 'TestData/ClassF#f1().');
    }

    public function testLocalVarForeachUnknownStaysNull(): void
    {
        $this->assertLocalMethCall('LocalVars.php', 'f1', 64, null);
    }

    /** Poison must win over the ClassF param: assign sets ClassF, ??= poisons it. */
    public function testAssignThenAssignOpPoisonBeatsParam(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 37, null);
    }

    /** Poison must win over the ClassF param: assign sets ClassF, =& poisons it. */
    public function testAssignThenAssignRefPoisonBeatsParam(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 44, null);
    }

    /** Short `[$f, $b] = ...` destructuring must poison every target. */
    public function testShortDestructurePoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 50, null);
    }

    /** Nested `list($a, list($f, $c)) = ...` must poison inner targets too. */
    public function testNestedListDestructurePoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 56, null);
    }

    /** `foreach ($items as &$f)` rebinds $f by reference: param ClassF must not resurrect. */
    public function testForeachByRefPoisonsParam(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 63, null);
    }

    public function testDecPoisonsLocal(): void
    {
        $this->assertLocalMethCall('OtherWrites.php', 'f1', 69, null);
    }

    /**
     * foreach ($x as $x): valueVar name equals the iterable name —
     * foreachValueType/iterableTypeOf must not mutually recurse (OOM).
     */
    public function testForeachSelfReferenceDoesNotRecurse(): void
    {
        $this->assertLocalMethCall('ForeachSelfRef.php', 'f1', 12, null);
    }

    /**
     * Source-order fidelity: the def is resolved when the call is left,
     * so a later reassignment must not affect an earlier call site.
     */
    public function testLastAssignWinsAtCallSite(): void
    {
        $this->assertLocalMethCall('LastWins.php', 'f1', 12, 'TestData/ClassF#f1().');
        $this->assertLocalMethCall('LastWins.php', 'b1', 14, 'TestData/ClassB#b1().');
    }

    /**
     * recordAssign must poison destructuring LHS targets itself
     * (List_/Array_), not rely on the List_ leave side-channel.
     */
    public function testRecordAssignPoisonsDestructuringLhs(): void
    {
        $stmts = $this->parser->parse(
            '<?php [$f, $b] = [1, 2]; list($a, list($c, $d)) = [1, [2, 3]];',
        );
        self::assertNotNull($stmts);

        $assigns = $this->findNodesFrom($stmts, static fn(Node $n): bool => $n instanceof Assign);
        self::assertCount(2, $assigns);
        foreach ($assigns as $assign) {
            self::assertInstanceOf(Assign::class, $assign);
            $this->types->recordAssign($assign);
        }

        $scope = $this->localScopes()[0] ?? null;
        self::assertNotNull($scope, 'top-level scope (key 0) must exist');
        foreach (['f', 'b', 'a', 'c', 'd'] as $name) {
            self::assertTrue($scope->has($name), "{$name} must be recorded");
            self::assertNull($scope->get($name), "{$name} must be poisoned (known-unknown)");
        }
    }

    /** recordAssign must keep plain Variable LHS binding a real type. */
    public function testRecordAssignStillSetsPlainVariable(): void
    {
        $stmts = $this->parser->parse('<?php namespace TestData; $v = new ClassF();');
        self::assertNotNull($stmts);

        $assigns = $this->findNodesFrom($stmts, static fn(Node $n): bool => $n instanceof Assign);
        self::assertCount(1, $assigns);
        self::assertInstanceOf(Assign::class, $assigns[0]);
        $this->types->recordAssign($assigns[0]);

        $scope = $this->localScopes()[0] ?? null;
        self::assertNotNull($scope);
        self::assertTrue($scope->has('v'));
        self::assertNotNull($scope->get('v'));
    }

    /**
     * Usage-pass simulation matching DocIndexer: leave-node order,
     * recordAssign/noteOtherWrite then methDef evaluated AT the call's
     * leave — later assignments must not affect earlier call sites.
     */
    private function assertLocalMethCall(
        string $filename,
        string $name,
        int $line,
        ?string $def,
    ): void {
        $path = self::TESTDATA_DIR . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $filename;
        $code = Reader::read($path);
        $stmts = $this->parser->parse($code);
        self::assertNotNull($stmts);

        $visitor = new class ($this->types, $name, $line) extends NodeVisitorAbstract {
            public MethodCall|NullsafeMethodCall|null $found = null;

            public ?string $def = null;

            public function __construct(
                private Types $types,
                private string $name,
                private int $line,
            ) {
            }

            public function leaveNode(Node $n): ?Node
            {
                if ($n instanceof Assign) {
                    $this->types->recordAssign($n);
                    return null;
                }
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
                    return null;
                }
                if (
                    ($n instanceof MethodCall || $n instanceof NullsafeMethodCall)
                    && $n->name instanceof Identifier
                    && $n->name->toString() === $this->name
                    && $n->getStartLine() === $this->line
                ) {
                    $this->found = $n;
                    $this->def = $this->types->methDef($n->var, $this->name);
                }
                return null;
            }
        };

        $traverser = new NodeTraverser(
            new NameResolver(),
            new ParentConnectingVisitor(),
            $visitor,
        );
        $traverser->traverse($stmts);

        $found = $visitor->found;
        self::assertNotNull($found, "no {$name} call at {$filename}:{$line}");
        $d = $visitor->def;
        if ($def === null) {
            self::assertNull($d);
            return;
        }
        self::assertNotNull($d, "expected def for {$filename}:{$line} {$name}");
        self::assertStringEndsWith($def, $d);
    }

    /**
     * @param  list<Node>  $stmts
     * @param  callable(Node): bool  $filter
     * @return list<Node>
     */
    private function findNodesFrom(array $stmts, callable $filter): array
    {
        $finder = new FindingVisitor($filter);
        $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor(), $finder);
        $traverser->traverse($stmts);
        return $finder->getFoundNodes();
    }

    /** @return array<int, Scope> */
    private function localScopes(): array
    {
        $reflection = new ReflectionClass($this->types);
        $property = $reflection->getProperty('scopes');
        return $property->getValue($this->types);
    }

    /** @return ?non-empty-string */
    private function findClassSymbol(string $className): ?string
    {
        foreach (array_keys($this->typeDefs()) as $symbol) {
            $symbol = (string) $symbol;
            if (str_ends_with($symbol, "/{$className}#")) {
                /** @var non-empty-string */
                return $symbol;
            }
        }
        return null;
    }

    /** @return list<Node> */
    private function findNodes(string $filename, callable $filter): array
    {
        $path = self::TESTDATA_DIR . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $filename;
        $code = Reader::read($path);
        $stmts = $this->parser->parse($code);
        self::assertNotNull($stmts);
        $finder = new FindingVisitor($filter);
        $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor(), $finder);
        $traverser->traverse($stmts);
        /** @var list<Node> */
        return $finder->getFoundNodes();
    }

    /** @return array<string, mixed> */
    private function typeDefs(): array
    {
        $reflection = new ReflectionClass($this->types);
        $property = $reflection->getProperty('defs');
        return $property->getValue($this->types);
    }

    private function assertName(string $filename, string $name, int $line, ?string $def): void
    {
        $x = $this->findNode(
            $filename,
            $line,
            static fn(Node $n): bool => $n instanceof Name && str_ends_with($n->toString(), $name),
        );

        self::assertInstanceOf(Name::class, $x);

        $d = $this->types->nameDef($x);
        if ($def === null) {
            self::assertNull($d);
            return;
        }
        self::assertNotNull($d);
        self::assertStringEndsWith($def, $d);
    }

    /**
     * @param  non-empty-string  $filename
     * @param  non-empty-string  $name
     * @param  non-empty-string  $def
     */
    private function assertConstFetch(string $filename, string $name, int $line, string $def): void
    {
        $x = $this->findNode(
            $filename,
            $line,
            static fn(Node $n): bool => $n instanceof ClassConstFetch
                && $n->name instanceof Identifier
                && $n->name->toString() === $name,
        );

        self::assertInstanceOf(ClassConstFetch::class, $x);
        self::assertInstanceOf(Identifier::class, $x->name);

        $d = $this->types->constDef($x->class, $name);
        self::assertNotNull($d);
        self::assertStringEndsWith($def, $d);
    }

    /**
     * @param  non-empty-string   $filename
     * @param  non-empty-string   $name
     * @param  ?non-empty-string  $def
     */
    private function assertMethCall(string $filename, string $name, int $line, ?string $def): void
    {
        $x = $this->findNode(
            $filename,
            $line,
            static fn(Node $n): bool => (
                $n instanceof MethodCall
                || $n instanceof NullsafeMethodCall
                || $n instanceof StaticCall
            )
                && $n->name instanceof Identifier
                && $n->name->toString() === $name,
        );

        self::assertContains($x::class, [MethodCall::class, NullsafeMethodCall::class, StaticCall::class]);
        self::assertInstanceOf(Identifier::class, $x->name);

        $d = $x instanceof StaticCall
            ? $this->types->methDef($x->class, $name)
            : $this->types->methDef($x->var, $name);

        if ($def !== null) {
            self::assertNotNull($d);
            self::assertStringEndsWith($def, $d);
        } else {
            self::assertNull($d);
        }
    }

    /**
     * @param  non-empty-string  $filename
     * @param  non-empty-string  $name
     * @param  non-empty-string  $def
     */
    private function assertPropFetch(string $filename, string $name, int $line, string $def): void
    {
        $x = $this->findNode(
            $filename,
            $line,
            static fn(Node $n): bool => (
                $n instanceof PropertyFetch
                || $n instanceof NullsafePropertyFetch
                || $n instanceof StaticPropertyFetch
            )
                && isset($n->name)
                && $n->name instanceof Identifier
                && $n->name->toString() === $name,
        );

        self::assertContains(
            $x::class,
            [PropertyFetch::class, NullsafePropertyFetch::class, StaticPropertyFetch::class],
        );
        self::assertInstanceOf(Identifier::class, $x->name);

        $d = $x instanceof StaticPropertyFetch
            ? $this->types->propDef($x->class, $name)
            : $this->types->propDef($x->var, $name);

        self::assertNotNull($d);
        self::assertStringEndsWith($def, $d);
    }

    /**
     * @param  non-empty-string  $filename
     * @param  callable(Node): bool  $filter
     */
    private function findNode(string $filename, int $line, callable $filter): Node
    {
        if (!isset($this->stmts[$filename])) {
            $filename = self::TESTDATA_DIR . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $filename;
            $code = Reader::read($filename);
            $stmts = $this->parser->parse($code);
            self::assertNotNull($stmts);
            $this->stmts[$filename] = $stmts;
        }

        $finder = new FindingVisitor(static fn(Node $n): bool => $filter($n) && $n->getStartLine() === $line);
        $t = new NodeTraverser(
            new NameResolver(),
            new ParentConnectingVisitor(),
            $finder,
        );
        $t->traverse($this->stmts[$filename]);
        $n = $finder->getFoundNodes()[0] ?? null;

        self::assertNotNull($n);
        return $n;
    }
}
