<?php

declare(strict_types=1);

namespace App\Support\Signing;

use RuntimeException;

final class SigningFailed extends RuntimeException
{
    public function isEncrypted(): bool
    {
        return str_contains(strtolower($this->getMessage()), 'encrypted');
    }
}
