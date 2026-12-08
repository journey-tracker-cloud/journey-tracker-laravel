<?php

declare(strict_types=1);

namespace Livewire;

class LivewireManager
{
    public function isLivewireRequest(): bool
    {
        return false;
    }

    public function originalPath(): string
    {
        return '';
    }
}
