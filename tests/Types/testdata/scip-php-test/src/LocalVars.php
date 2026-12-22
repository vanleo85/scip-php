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

    public function nativeParam(ClassF $f): void
    {
        $f->f1();
    }

    /**
     * @param ClassF $f
     */
    public function docParam(object $f): void
    {
        $f->f1();
    }

    public function untypedParam($f): void
    {
        $f->f1();
    }

    private function makeUnknown(): mixed
    {
        return null;
    }
}
