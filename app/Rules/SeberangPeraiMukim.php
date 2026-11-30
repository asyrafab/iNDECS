<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

/** KEJ-001: a lot's mukim must belong to the Seberang Perai district chosen on the same row (lots.N.district). */
final class SeberangPeraiMukim implements DataAwareRule, ValidationRule
{
    private array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $district = Arr::get($this->data, preg_replace('/\.mukim$/', '.district', $attribute));
        $allowed = is_string($district) ? (config('seberang_perai.mukims')[$district] ?? []) : [];
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $fail('Pilih mukim dalam daerah Seberang Perai yang dipilih.');
        }
    }
}
