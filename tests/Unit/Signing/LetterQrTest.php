<?php

declare(strict_types=1);

namespace Tests\Unit\Signing;

use App\Services\Signing\LetterRenderer;
use PHPUnit\Framework\TestCase;

/** KEJ-001: the printed QR must be a real QR grid, not a solid block. */
final class LetterQrTest extends TestCase
{
    public function test_qr_modules_have_finder_patterns_and_mixed_modules(): void
    {
        $grid = LetterRenderer::qrModules('https://indecs.mbsp.gov.my/sahkan/K7M2P9QX4R8T');
        $size = count($grid);

        $this->assertGreaterThanOrEqual(21, $size);
        $this->assertSame($size, count($grid[0]));
        // Top-left finder: dark outer ring, light ring, dark 3x3 centre.
        foreach (range(0, 6) as $i) {
            $this->assertTrue($grid[0][$i] && $grid[6][$i] && $grid[$i][0] && $grid[$i][6]);
        }
        $this->assertFalse($grid[1][1]);
        $this->assertTrue($grid[3][3]);
        // Separator after the finder is light; top-right finder is dark at its corner.
        $this->assertFalse($grid[0][7]);
        $this->assertTrue($grid[0][$size - 1]);
        $dark = array_sum(array_map(fn (array $row): int => count(array_filter($row)), $grid));
        $this->assertGreaterThan($size * $size * 0.3, $dark);
        $this->assertLessThan($size * $size * 0.7, $dark);
    }
}
