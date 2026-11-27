<?php

declare(strict_types=1);

namespace App\Services\Intake;

use App\Models\ApplicationType;

/**
 * Guided start (ADR-414): the PSP's answers to AMIRA's questions, from a query string or form, kept only when they
 * are values iNDECS offers. Unknown keys and values are dropped silently. A site-condition answer of "none" is sent
 * as "tiada" so it can be told apart from a skipped question.
 */
final class IntakeAnswers
{
    public const KEYS = ['application_type', 'work_type', 'building_category', 'storeys', 'floor_area', 'site_conditions', 'lighting_types'];

    /** @return array{application_type?: string, work_type?: string, building_category?: string, storeys?: int, floor_area?: float, site_conditions?: list<string>, lighting_types?: list<string>} */
    public static function clean(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $clean = [];
        $type = $input['application_type'] ?? null;
        if (is_string($type) && in_array($type, ApplicationType::PORTAL_TYPES, true)) {
            $clean['application_type'] = $type;
        }
        foreach (['work_type' => 'kaunter.work_types', 'building_category' => 'kaunter.building_categories'] as $key => $options) {
            if (is_string($input[$key] ?? null) && array_key_exists($input[$key], (array) config($options))) {
                $clean[$key] = $input[$key];
            }
        }
        $storeys = $input['storeys'] ?? null;
        if ((is_int($storeys) || (is_string($storeys) && ctype_digit($storeys))) && (int) $storeys >= 1 && (int) $storeys <= 100) {
            $clean['storeys'] = (int) $storeys;
        }
        $area = $input['floor_area'] ?? null;
        if (is_numeric($area) && (float) $area >= 1 && (float) $area <= 1000000) {
            $clean['floor_area'] = (float) $area;
        }
        if (($input['site_conditions'] ?? null) === 'tiada') {
            $clean['site_conditions'] = [];
        } elseif (is_array($input['site_conditions'] ?? null)) {
            $conditions = self::listOf($input['site_conditions'], array_keys((array) config('kaunter.site_conditions')));
            if ($conditions !== []) {
                $clean['site_conditions'] = $conditions;
            }
        }
        if (is_array($input['lighting_types'] ?? null)) {
            $lighting = self::listOf($input['lighting_types'], array_keys((array) config('airs.lighting_types')));
            if ($lighting !== []) {
                $clean['lighting_types'] = $lighting;
            }
        }

        return $clean;
    }

    /** Canonical query for links: answered keys only, "none" as "tiada". */
    public static function toQuery(array $answers): array
    {
        $query = [];
        foreach (self::KEYS as $key) {
            if (! array_key_exists($key, $answers) || $key === 'application_type') {
                continue;
            }
            $query[$key] = $key === 'site_conditions' && $answers[$key] === [] ? 'tiada' : $answers[$key];
        }

        return $query;
    }

    /** @return list<string> */
    private static function listOf(array $values, array $allowed): array
    {
        return array_values(array_unique(array_filter($values, fn ($value) => is_string($value) && in_array($value, $allowed, true))));
    }
}
