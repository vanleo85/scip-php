<?php

declare(strict_types=1);

namespace TestData;

class LocalVars
{
    public function assignNew(): void
    {
        $f = new ClassF();
        $f->f1();
    }

    public function assignStatic(): void
    {
        $a = ClassF::f2();
        $a->a1();
    }

    public function assignNewNullsafe(): void
    {
        $f = new ClassF();
        $f?->f1();
    }

    public function assignUnknown(): void
    {
        $f = $this->makeUnknown();
        $f->f1();
    }

    private function makeUnknown(): mixed
    {
        return null;
    }
}
