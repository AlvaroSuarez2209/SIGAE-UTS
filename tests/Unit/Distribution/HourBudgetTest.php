<?php

namespace Tests\Unit\Distribution;

use App\Services\Distribution\HourBudget;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Segunda revisión de la directora, punto 5: aritmética pura en minutos
 * para el tope semanal de horas por tipo de vinculación — sin acceso a
 * base de datos, ver el docblock de la propia clase.
 */
class HourBudgetTest extends TestCase
{
    public function test_53_academic_hours_plus_15_minutes_is_exactly_2400_minutes(): void
    {
        $this->assertSame(2400, HourBudget::academicHoursToMinutes(53, 15));
    }

    public function test_the_full_time_weekly_limit_is_2400_minutes(): void
    {
        $this->assertSame(2400, HourBudget::weeklyLimitMinutes(40));
    }

    public function test_exactly_at_the_full_time_limit_is_accepted(): void
    {
        $this->assertSame(0, HourBudget::exceedsBy(2400, 2400));
    }

    public function test_one_minute_over_the_full_time_limit_exceeds_by_one(): void
    {
        $this->assertSame(1, HourBudget::exceedsBy(2401, 2400));
    }

    public function test_26_academic_hours_plus_30_minutes_is_exactly_1200_minutes(): void
    {
        $this->assertSame(1200, HourBudget::academicHoursToMinutes(26, 30));
    }

    public function test_the_half_time_weekly_limit_is_1200_minutes(): void
    {
        $this->assertSame(1200, HourBudget::weeklyLimitMinutes(20));
    }

    public function test_exactly_at_the_half_time_limit_is_accepted(): void
    {
        $this->assertSame(0, HourBudget::exceedsBy(1200, 1200));
    }

    public function test_one_minute_over_the_half_time_limit_exceeds_by_one(): void
    {
        $this->assertSame(1, HourBudget::exceedsBy(1201, 1200));
    }

    public function test_fraction_033_is_15_minutes(): void
    {
        $this->assertSame(15, HourBudget::fractionToMinutes(0.33));
    }

    public function test_fraction_066_is_30_minutes(): void
    {
        $this->assertSame(30, HourBudget::fractionToMinutes(0.66));
    }

    public function test_fraction_zero_is_zero_minutes(): void
    {
        $this->assertSame(0, HourBudget::fractionToMinutes(0.0));
    }

    public function test_an_invalid_fraction_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        HourBudget::fractionToMinutes(0.5);
    }

    /**
     * SUPUESTO 1 del prompt: el acumulado del semestre es el total
     * semanal × 17 semanas, sin redondear.
     */
    public function test_semester_accumulated_is_weekly_minutes_times_17_without_rounding(): void
    {
        $this->assertSame(2400 * 17, HourBudget::semesterMinutes(2400));
        $this->assertSame(1215 * 17, HourBudget::semesterMinutes(1215));
    }

    public function test_describe_minutes_without_remainder_omits_the_plus_zero(): void
    {
        $this->assertSame('53 horas académicas', HourBudget::describeMinutes(2385));
    }

    public function test_describe_minutes_with_remainder_shows_it(): void
    {
        $this->assertSame('53 horas académicas + 15 min', HourBudget::describeMinutes(2400));
    }

    public function test_describe_minutes_uses_singular_for_one_academic_hour(): void
    {
        $this->assertSame('1 hora académica', HourBudget::describeMinutes(45));
    }
}
