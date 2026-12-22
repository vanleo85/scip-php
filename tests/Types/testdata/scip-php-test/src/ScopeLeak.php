<?php

declare(strict_types=1);

namespace TestData;

class ScopeLeak
{
    public function first(): void
    {
        $f = new ClassF();
        $f->f1();
    }

    public function second(): void
    {
        $f->f1();
    }
}
