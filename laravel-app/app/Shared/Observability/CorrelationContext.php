<?php

namespace App\Shared\Observability;

use Illuminate\Support\Str;

final class CorrelationContext
{
    private ?string $id = null;

    public function setFromHeader(?string $incoming): string
    {
        $candidate = is_string($incoming) ? trim($incoming) : '';
        if ($candidate !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $candidate) === 1) {
            $this->id = $candidate;
        } else {
            $this->id = (string) Str::uuid();
        }

        return $this->id;
    }

    public function set(string $id): void
    {
        $this->id = $id;
    }

    public function get(): string
    {
        return $this->id ??= (string) Str::uuid();
    }

    public function getOrNull(): ?string
    {
        return $this->id;
    }

    public function reset(): void
    {
        $this->id = null;
    }
}
