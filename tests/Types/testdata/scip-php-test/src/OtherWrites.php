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
}
