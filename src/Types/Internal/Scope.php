<?php

declare(strict_types=1);

namespace ScipPhp\Types\Internal;

use function array_key_exists;

/**
 * Function-scoped local variable types (P0: last-assign-wins, straight-line only).
 * has()=true + get()=null means "known unknown" — type() must NOT fall through
 * to param/foreach after an unsupported write.
 */
final class Scope
{
    /** @var array<string, Type|null> */
    private array $vars = [];

    public function set(string $varName, ?Type $type): void
    {
        $this->vars[$varName] = $type;
    }

    public function get(string $varName): ?Type
    {
        return array_key_exists($varName, $this->vars) ? $this->vars[$varName] : null;
    }

    public function has(string $varName): bool
    {
        return array_key_exists($varName, $this->vars);
    }

    /**
     * Poison the var (known-unknown). Must NOT unset: unset() would let type()
     * fall through to param/foreach and emit false refs after ??=/destructuring.
     */
    public function remove(string $varName): void
    {
        $this->vars[$varName] = null;
    }
}
