<?php

namespace Tests\Unit;

use App\Services\DutyScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

/** Sign-in after the 30-minute window needs a reason; half the duty or more late is half pay. */
class LateSignInTest extends TestCase
{
    private const ZONE = 'Asia/Kolkata';

    /** A 12-hour duty, 8 am to 8 pm. */
    private function check(string $now, array $data = [], string $end = '2026-11-16 20:00'): ?array
    {
        $method = new ReflectionMethod(DutyScheduleService::class, 'lateSignIn');
        $service = $this->app->make(DutyScheduleService::class);

        return $method->invoke(
            $service,
            CarbonImmutable::parse('2026-11-16 08:00', self::ZONE),
            CarbonImmutable::parse($end, self::ZONE),
            CarbonImmutable::parse($now, self::ZONE),
            $data,
            'session',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['homecare.attendance.signin_late_minutes' => 30]);
    }

    public function test_within_thirty_minutes_needs_no_reason(): void
    {
        $this->assertNull($this->check('2026-11-16 08:30'));
    }

    public function test_later_without_a_reason_is_refused(): void
    {
        try {
            $this->check('2026-11-16 08:31');
            $this->fail('Sign-in was allowed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('give a reason for being late', $e->errors()['duty'][0]);
        }
    }

    public function test_late_with_a_reason_is_recorded_at_full_pay(): void
    {
        $late = $this->check('2026-11-16 13:59', ['late_reason' => ' Traffic ']);

        $this->assertSame('Traffic', $late['reason']);
        $this->assertSame(359, $late['minutes']);
        $this->assertFalse($late['half_pay']);
    }

    public function test_half_the_duty_or_more_late_is_half_pay(): void
    {
        $this->assertTrue($this->check('2026-11-16 14:00', ['late_reason' => 'Bus strike'])['half_pay']);
        $this->assertTrue($this->check('2026-11-16 19:00', ['reason' => 'Bus strike'])['half_pay']);
    }

    public function test_a_24_hour_day_is_half_pay_from_12_hours_late(): void
    {
        $end = '2026-11-17 08:00';
        $this->assertFalse($this->check('2026-11-16 19:59', ['late_reason' => 'x'], $end)['half_pay']);
        $this->assertTrue($this->check('2026-11-16 20:00', ['late_reason' => 'x'], $end)['half_pay']);
    }
}
