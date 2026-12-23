<?php

declare(strict_types=1);

namespace TestData;

class LastWins
{
    public function lastAssignWins(ClassF $a, ClassB $b): void
    {
        $v = new ClassF();
        $v->f1();
        $v = new ClassB();
        $v->b1(1, new ClassF());
    }
}
