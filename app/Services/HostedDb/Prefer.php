<?php

namespace App\Services\HostedDb;

/** PostgREST's Prefer header: return=…, count=…, resolution=…, missing=default. */
final class Prefer
{
    public ?string $return = null;

    public ?string $count = null;

    public ?string $resolution = null;

    public bool $missingDefault = false;

    public static function parse(?string $header): self
    {
        $prefer = new self();
        foreach (preg_split('/\s*,\s*/', (string) $header, -1, PREG_SPLIT_NO_EMPTY) as $item) {
            [$key, $value] = array_pad(explode('=', $item, 2), 2, '');
            match (trim($key)) {
                'return' => $prefer->return = trim($value),
                'count' => $prefer->count = trim($value),
                'resolution' => $prefer->resolution = trim($value),
                'missing' => $prefer->missingDefault = trim($value) === 'default',
                default => null,
            };
        }

        return $prefer;
    }

    public function wantsRows(): bool
    {
        return $this->return === 'representation';
    }
}
