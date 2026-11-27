<?php

declare(strict_types=1);

/** Read only a linked staff name; the workshop remains usable if core is offline. */
function linked_staff_profile(string $number, ?callable $find = null): ?array
{
    if (! preg_match('/^[0-9]{1,30}$/D', $number)) {
        return null;
    }

    try {
        if ($find === null) {
            $root = dirname(__DIR__, 3);
            require_once $root.'/vendor/autoload.php';
            $app = require $root.'/bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $find = static fn (string $staffNo) => \Illuminate\Support\Facades\DB::table('users')
                ->where('staff_number', $staffNo)->where('account_type', 'staff')->where('is_active', true)
                ->first(['staff_number', 'account_type', 'is_active', 'name']);
        }
        $row = (array) ($find($number) ?? []);
        if (($row['staff_number'] ?? null) !== $number || ($row['account_type'] ?? null) !== 'staff'
            || ! in_array($row['is_active'] ?? null, [true, 1, '1'], true)
            || ! is_string($row['name'] ?? null) || trim($row['name']) === '') {
            return null;
        }

        return ['name' => trim($row['name']), 'post' => '', 'unit' => ''];
    } catch (\Throwable $error) {
        error_log('[bengkel-urs] Staff name lookup unavailable: '.$error::class);

        return null;
    }
}
