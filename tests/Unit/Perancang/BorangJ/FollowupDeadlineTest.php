<?php

namespace Tests\Unit\Perancang\BorangJ;

use App\Services\Perancang\BorangJ\FollowupDeadline;
use PHPUnit\Framework\TestCase;

class FollowupDeadlineTest extends TestCase
{
    public function test_adds_115_days(): void
    {
        $this->assertSame(115, FollowupDeadline::DAYS);
        $this->assertSame('2027-01-10', FollowupDeadline::from('2026-09-17'));
    }
}
