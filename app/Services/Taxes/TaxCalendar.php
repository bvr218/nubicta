<?php

namespace App\Services\Taxes;

use App\Models\Company;
use App\Models\TaxDeadline;
use App\Services\Sales\CollectionAutomation;
use App\Support\CurrentCompany;
use Illuminate\Support\Carbon;

/**
 * Vencimientos tributarios nacionales sugeridos.
 *
 * Desde el Decreto 2229 de 2023 los plazos se fijan en días hábiles: IVA, retención en la fuente y las cuotas de renta de
 * personas jurídicas vencen entre el 7.º y el 16.º día hábil del mes según el último dígito del NIT (1 = 7.º … 0 = 16.º).
 * Verificado con el calendario 2026 (mayo 12–26, julio 9–24) y con el comunicado DIAN 128 de 2025 (enero 2027: 13–26).
 * Las fechas quedan como "sugeridas" hasta que el usuario las confirma contra el calendario oficial.
 */
class TaxCalendar
{
    /** Festivos de Colombia (Ley 51 de 1983) del año, más los adicionales configurados. @return array<string,true> */
    public static function holidays(int $year, array $extra = []): array
    {
        $easter = self::easter($year);
        $monday = fn (Carbon $d) => $d->isMonday() ? $d : $d->next(Carbon::MONDAY);
        $days = [
            Carbon::create($year, 1, 1), Carbon::create($year, 5, 1), Carbon::create($year, 7, 20), Carbon::create($year, 8, 7),
            Carbon::create($year, 12, 8), Carbon::create($year, 12, 25),
            $easter->copy()->subDays(3), $easter->copy()->subDays(2),
        ];
        foreach ([[1, 6], [3, 19], [6, 29], [8, 15], [10, 12], [11, 1], [11, 11]] as [$m, $d]) {
            $days[] = $monday(Carbon::create($year, $m, $d));
        }
        foreach ([43, 64, 71] as $offset) {
            $days[] = $monday($easter->copy()->addDays($offset));
        }
        $out = [];
        foreach ($days as $d) {
            $out[$d->toDateString()] = true;
        }
        foreach ($extra as $d) {
            $out[$d] = true;
        }

        return $out;
    }

    /** Domingo de Pascua (algoritmo gregoriano anónimo; no depende de la extensión calendar de PHP). */
    public static function easter(int $y): Carbon
    {
        $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);

        return Carbon::create($y, $month, (($h + $l - 7 * $m + 114) % 31) + 1)->startOfDay();
    }

    /** n-ésimo día hábil (lunes a viernes sin festivos) del mes. */
    public static function businessDay(int $year, int $month, int $n, array $extra = []): Carbon
    {
        $holidays = self::holidays($year, $extra);
        $d = Carbon::create($year, $month, 1)->startOfDay();
        $count = 0;
        while (true) {
            if (! $d->isWeekend() && ! isset($holidays[$d->toDateString()])) {
                if (++$count === $n) {
                    return $d;
                }
            }
            $d->addDay();
        }
    }

    /** Día hábil que corresponde al último dígito del NIT (1 → 7.º … 9 → 15.º, 0 → 16.º). */
    public static function slot(int $digit): int
    {
        return 6 + ($digit === 0 ? 10 : $digit);
    }

    public static function digit(?Company $company): ?int
    {
        $nit = preg_replace('/\D/', '', (string) $company?->nit);

        return $nit === '' ? null : (int) substr($nit, -1);
    }

    /** @return list<string> fechas Y-m-d */
    public static function extraHolidays(array $s): array
    {
        preg_match_all('/\d{4}-\d{2}-\d{2}/', (string) ($s['extra_holidays'] ?? ''), $m);

        return $m[0];
    }

    /**
     * Crea los vencimientos que faltan desde hoy hasta $months meses adelante (los pasados no: no sabemos si ya se presentaron). No toca los que ya existen
     * (el usuario pudo confirmarlos, moverlos o marcarlos presentados).
     */
    public function generate(?Carbon $today = null, int $months = 12): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $s = CollectionAutomation::settings('cumplimiento');
        $digit = self::digit(Company::query()->find(CurrentCompany::id()));
        if ($digit === null) {
            return 0;
        }
        $extra = self::extraHolidays($s);
        $n = self::slot($digit);
        $until = $today->copy()->addMonthsNoOverflow($months)->endOfMonth();
        $created = 0;
        $expected = [];
        $add = function (string $obligation, string $label, Carbon $from, Carbon $to, int $dueYear, int $dueMonth) use (&$created, &$expected, $today, $until, $n, $extra) {
            $due = self::businessDay($dueYear, $dueMonth, $n, $extra);
            if ($due->lt($today) || $due->gt($until)) {
                return;
            }
            $expected[$obligation][] = $label;
            $row = TaxDeadline::query()->firstOrCreate(['obligation' => $obligation, 'label' => $label], [
                'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(), 'due_date' => $due->toDateString(), 'generated' => true,
            ]);
            $created += $row->wasRecentlyCreated ? 1 : 0;
        };
        $months = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        for ($y = $today->year - 1; $y <= $until->year; $y++) {
            $iva = (string) ($s['iva_period'] ?? 'Bimestral');
            $size = $iva === 'Cuatrimestral' ? 4 : ($iva === 'Bimestral' ? 2 : 0);
            for ($m = 1; $size && $m <= 12; $m += $size) {
                $from = Carbon::create($y, $m, 1);
                $to = Carbon::create($y, $m + $size - 1, 1)->endOfMonth();
                $due = $to->copy()->addDay();
                $add('iva', "IVA {$months[$m]}–{$months[$m + $size - 1]} $y", $from, $to, $due->year, $due->month);
            }
            if ($s['withholding'] ?? true) {
                for ($m = 1; $m <= 12; $m++) {
                    $from = Carbon::create($y, $m, 1);
                    $due = $from->copy()->addMonthNoOverflow();
                    $add('retencion', "Retención en la fuente {$months[$m]} $y", $from, $from->copy()->endOfMonth(), $due->year, $due->month);
                }
            }
            if ($s['income_tax'] ?? true) {
                $from = Carbon::create($y, 1, 1);
                $to = Carbon::create($y, 12, 31);
                $add('renta', "Renta año gravable $y – declaración y primera cuota", $from, $to, $y + 1, 5);
                $add('renta', "Renta año gravable $y – segunda cuota", $from, $to, $y + 1, 7);
            }
        }

        // Si cambió el periodo del IVA (bimestral ↔ cuatrimestral, o dejó de ser responsable), los vencimientos de IVA futuros calculados con el
        // periodo anterior sobran. Solo se quitan los que nadie tocó: pendientes y sin confirmar.
        TaxDeadline::query()->where('obligation', 'iva')->where('generated', true)->where('status', 'pendiente')->where('confirmed', false)
            ->whereDate('due_date', '>=', $today->toDateString())->whereNotIn('label', $expected['iva'] ?? [])->delete();

        return $created;
    }
}
