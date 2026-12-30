<?php

namespace Tests\Feature;

use App\Support\HoraLocal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HoraLocalTest extends TestCase
{
    use RefreshDatabase;

    public function test_today_and_day_limits_follow_mexico_time(): void
    {
        // 28/12 a las 20:00 en México, ya 29/12 en UTC.
        $this->travelTo(Carbon::parse('2026-12-29 02:00:00'));

        $this->assertSame('2026-12-28 00:00:00', HoraLocal::hoy()->toDateTimeString());
        $this->assertSame('2026-12-28 06:00:00', HoraLocal::inicioDelDia('2026-12-28')->toDateTimeString());
        $this->assertSame('2026-12-29 05:59:59', HoraLocal::finDelDia('2026-12-28')->toDateTimeString());
    }

    public function test_the_macro_converts_without_changing_the_original(): void
    {
        $guardada = Carbon::parse('2026-12-29 02:00:00');

        $this->assertSame('28/12/2026 20:00', $guardada->enHoraLocal()->format('d/m/Y H:i'));
        $this->assertSame('2026-12-29 02:00:00', $guardada->toDateTimeString());
    }
}
