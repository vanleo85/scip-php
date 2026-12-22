<?php

declare(strict_types=1);

namespace TestData;

class PropertyHookSample
{
    public bool $isNotification {
        get => $this->flag;
        set (bool $v) {
            $this->flag = $v;
        }
    }

    private bool $flag = false;
}
