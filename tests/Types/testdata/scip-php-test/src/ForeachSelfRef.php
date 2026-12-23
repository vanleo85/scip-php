<?php

declare(strict_types=1);

namespace TestData;

class ForeachSelfRef
{
    public function selfRef($x): void
    {
        foreach ($x as $x) {
            $x->f1();
        }
    }
}
