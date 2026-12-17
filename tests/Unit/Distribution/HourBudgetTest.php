<?php

namespace Tests\Unit\Distribution;

use App\Services\Distribution\HourBudget;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Prompt 1 (horas con decimales): aritmética pura, sin floats, para el
 * tope semanal de horas por tipo de vinculación con horas académicas
 * decimales — ver el docblock de la propia clase.
 */
class HourBudgetTest extends TestCase
{
    public function test_hundredths_from_decimal_string_with_comma(): void
    {
        $this->assertSame(533, HourBudget::hundredthsFromDecimalString('5,33'));
    }

    public function test_hundredths_from_decimal_string_with_dot(): void
    {
        $this->assertSame(533, HourBudget::hundredthsFromDecimalString('5.33'));
    }

    public function test_hundredths_from_decimal_string_without_decimals(): void
    {
        $this->assertSame(400, HourBudget::hundredthsFromDecimalString('4'));
    }

    public function test_hundredths_from_decimal_string_for_small_fractions(): void
    {
        $this->assertSame(66, HourBudget::hundredthsFromDecimalString('0,66'));
        $this->assertSame(1, HourBudget::hundredthsFromDecimalString('0,01'));
    }

    public function test_format_hundredths_as_decimal_omits_trailing_zeros(): void
    {
        $this->assertSame('53,33', HourBudget::formatHundredthsAsDecimal(5333));
        $this->assertSame('4', HourBudget::formatHundredthsAsDecimal(400));
        $this->assertSame('0,5', HourBudget::formatHundredthsAsDecimal(50));
    }

    /**
     * Las centihoras x 45 dan centiminutos EXACTOS, sin ninguna
     * división — nunca redondean. 533 centihoras (5,33 horas académicas)
     * son 23.985 centiminutos, es decir 239,85 minutos exactos.
     */
    public function test_centiminutes_from_hundredths_is_exact_multiplication(): void
    {
        $this->assertSame(23985, HourBudget::centiminutesFromHundredths(533));
    }

    public function test_centiminutes_from_extra_minutes(): void
    {
        $this->assertSame(1500, HourBudget::centiminutesFromExtraMinutes(15));
        $this->assertSame(0, HourBudget::centiminutesFromExtraMinutes(0));
    }

    /** El tope semanal de tiempo completo (40 h) es 2.400 min = 240.000 centiminutos. */
    public function test_weekly_limit_centiminutes_for_full_time(): void
    {
        $this->assertSame(240000, HourBudget::weeklyLimitCentiminutes(40));
    }

    public function test_weekly_limit_centiminutes_for_half_time(): void
    {
        $this->assertSame(120000, HourBudget::weeklyLimitCentiminutes(20));
    }

    public function test_exceeds_by_centiminutes_is_zero_exactly_at_the_limit(): void
    {
        $this->assertSame(0, HourBudget::exceedsByCentiminutes(240000, 240000));
    }

    public function test_exceeds_by_centiminutes_one_over_the_limit(): void
    {
        $this->assertSame(1, HourBudget::exceedsByCentiminutes(240001, 240000));
    }

    /**
     * 26,67 horas académicas x 45 = 1.200,15 min, que SÍ supera el tope
     * de 1.200 min (medio tiempo) aunque redondeado a minutos enteros
     * diera 1.200 exactos — la prueba de que comparar en centiminutos
     * (nunca redondeando antes) es necesaria, no solo una preferencia de
     * estilo.
     */
    public function test_26_67_academic_hours_exceeds_the_half_time_limit_without_rounding(): void
    {
        $totalCentiminutes = HourBudget::centiminutesFromHundredths(HourBudget::hundredthsFromDecimalString('26,67'));
        $limitCentiminutes = HourBudget::weeklyLimitCentiminutes(20);

        $this->assertSame(120015, $totalCentiminutes);
        $this->assertGreaterThan($limitCentiminutes, $totalCentiminutes);
    }

    public function test_26_66_academic_hours_fits_the_half_time_limit(): void
    {
        $totalCentiminutes = HourBudget::centiminutesFromHundredths(HourBudget::hundredthsFromDecimalString('26,66'));
        $limitCentiminutes = HourBudget::weeklyLimitCentiminutes(20);

        $this->assertSame(119970, $totalCentiminutes);
        $this->assertLessThanOrEqual($limitCentiminutes, $totalCentiminutes);
    }

    /** 40 h -> 5.333 centihoras (53,33 horas académicas); 20 h -> 2.666 (26,66). */
    public function test_weekly_limit_hundredths_for_full_time_is_5333(): void
    {
        $this->assertSame(5333, HourBudget::weeklyLimitHundredths(40));
    }

    public function test_weekly_limit_hundredths_for_half_time_is_2666(): void
    {
        $this->assertSame(2666, HourBudget::weeklyLimitHundredths(20));
    }

    public function test_extra_minutes_label_hundredths_matches_the_screen_labels(): void
    {
        $this->assertSame(0, HourBudget::extraMinutesLabelHundredths(0));
        $this->assertSame(33, HourBudget::extraMinutesLabelHundredths(15));
        $this->assertSame(66, HourBudget::extraMinutesLabelHundredths(30));
    }

    public function test_an_invalid_extra_minutes_value_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        HourBudget::extraMinutesLabelHundredths(20);
    }

    /** 53,33 horas académicas x 45 = 2.399,85 min, que trunca a 2.399 min (no 2.400). */
    public function test_describe_hundredths_shows_hours_and_minutes(): void
    {
        $this->assertSame('53,33 horas académicas (2.399 min)', HourBudget::describeHundredths(5333));
    }

    /**
     * SUPUESTO (docs/reglas-sigae.md): el acumulado del semestre es el
     * total semanal x 17 semanas, sin redondear — nunca se deriva de las
     * fechas reales de ningún periodo académico.
     */
    public function test_semester_hundredths_is_weekly_hundredths_times_17_without_rounding(): void
    {
        $this->assertSame(5333 * 17, HourBudget::semesterHundredths(5333));
    }
}
