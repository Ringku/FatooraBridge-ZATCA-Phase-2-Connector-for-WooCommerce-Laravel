<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Regression: Laravel writes timestamps without an offset, so a database session in the
 * server's local zone (here +06) shifted every timestamptz by hours. That made fresh
 * idempotency keys look expired and defeated TOTP replay protection.
 */
class TimestampRoundTripTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function database_session_uses_the_application_timezone(): void
    {
        $this->assertSame('UTC', DB::selectOne('SHOW TIME ZONE')->TimeZone);
        $this->assertSame('UTC', config('app.timezone'));
    }

    #[Test]
    public function timestamps_survive_a_round_trip_unchanged(): void
    {
        $written = Carbon::parse('2026-10-21 10:00:00', 'UTC');
        DB::table('announcements')->insert([
            'id' => '0199f0a0-0000-7000-8000-000000000001',
            'title' => 't',
            'body' => 'b',
            'starts_at' => $written,
        ]);

        $epoch = (int) DB::table('announcements')->selectRaw('extract(epoch from starts_at) as e')->value('e');

        $this->assertSame($written->getTimestamp(), $epoch);
    }
}
