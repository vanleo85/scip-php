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

    /**
     * @param list<ClassF> $items
     */
    public function foreachList(array $items): void
    {
        foreach ($items as $item) {
            $item->f1();
        }
    }

    public function foreachUnknown(array $items): void
    {
        foreach ($items as $item) {
            $item->f1();
        }
    }

    /** @var list<ClassF> */
    private array $fs = [];

    public function foreachProp(): void
    {
        foreach ($this->fs as $f) {
            $f->f1();
        }
    }

    private function makeUnknown(): mixed
    {
        return null;
    }
}
