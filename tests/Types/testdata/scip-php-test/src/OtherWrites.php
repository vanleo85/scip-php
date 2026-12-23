<?php

declare(strict_types=1);

namespace TestData;

class OtherWrites
{
    public function assignOpPoisons(ClassF $f): void
    {
        $f ??= new ClassF();
        $f->f1();
    }

    public function assignRefPoisons(ClassF $f): void
    {
        $f =& $GLOBALS['g'];
        $f->f1();
    }

    public function unsetPoisons(ClassF $f): void
    {
        unset($f);
        $f->f1();
    }

    public function incPoisons(ClassF $f): void
    {
        $f++;
        $f->f1();
    }

    public function assignThenAssignOpPoisons(ClassF $f): void
    {
        $f = new ClassF();
        $f ??= null;
        $f->f1();
    }

    public function assignThenAssignRefPoisons(ClassF $f): void
    {
        $f = new ClassF();
        $f =& $GLOBALS['g'];
        $f->f1();
    }

    public function shortDestructurePoisons(ClassF $f): void
    {
        [$f, $b] = [1, 2];
        $f->f1();
    }

    public function nestedListPoisons(ClassF $f): void
    {
        list($a, list($f, $c)) = [1, [2, 3]];
        $f->f1();
    }

    public function foreachByRefPoisons(ClassF $f, array $items): void
    {
        foreach ($items as &$f) {
        }
        $f->f1();
    }

    public function decPoisons(ClassF $f): void
    {
        $f--;
        $f->f1();
    }
}
