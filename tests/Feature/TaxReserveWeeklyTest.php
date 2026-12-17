<?php

namespace Tests\Feature;

use App\Mail\TaxReserveWeeklyMail;
use App\Models\TaxDeadline;
use Illuminate\Support\Facades\Mail;

class TaxReserveWeeklyTest extends TaxReserveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setting('reserva_impuestos', ['enabled' => true, 'accounts' => [$this->reserve], 'emails' => 'gerencia@jfm.test, aux@jfm.test']);
    }

    public function test_sends_weekly_mail_with_amount_to_separate(): void
    {
        $this->scenario();
        $this->artisan('taxes:reserve-weekly')->assertSuccessful();

        Mail::assertSent(TaxReserveWeeklyMail::class, function (TaxReserveWeeklyMail $m) {
            $this->assertSame('Esta semana separa $2.100.000 para la DIAN — Empresa Prueba SAS', $m->envelope()->subject);
            $m->assertSeeInHtml('Esta semana separa', false);
            $m->assertSeeInHtml('$2.100.000', false);

            return $m->hasTo('gerencia@jfm.test') && $m->hasTo('aux@jfm.test');
        });
    }

    public function test_subject_says_up_to_date_when_nothing_missing(): void
    {
        $this->scenario();
        $this->ledger('2026-12-08', '11200502', 5000000, 0, 'CC-1-2');
        $this->artisan('taxes:reserve-weekly')->assertSuccessful();

        Mail::assertSent(TaxReserveWeeklyMail::class, fn ($m) => $m->envelope()->subject === 'Reserva de impuestos al día — Empresa Prueba SAS');
    }

    public function test_does_not_send_when_disabled_or_without_emails(): void
    {
        $this->scenario();
        $this->setting('reserva_impuestos', ['enabled' => false, 'accounts' => [$this->reserve], 'emails' => 'gerencia@jfm.test']);
        $this->artisan('taxes:reserve-weekly')->assertSuccessful();
        $this->setting('reserva_impuestos', ['enabled' => true, 'accounts' => [$this->reserve], 'emails' => '']);
        $this->setting('cumplimiento', ['iva_period' => 'Bimestral', 'withholding' => true, 'emails' => '']);
        $this->artisan('taxes:reserve-weekly')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_urgent_mail_is_marked(): void
    {
        $this->scenario();
        TaxDeadline::query()->create(['obligation' => 'retencion', 'label' => 'Retención en la fuente noviembre 2026', 'period_from' => '2026-11-01',
            'period_to' => '2026-11-30', 'due_date' => '2026-12-15', 'generated' => true]);
        $this->artisan('taxes:reserve-weekly')->assertSuccessful();

        Mail::assertSent(TaxReserveWeeklyMail::class, function ($m) {
            $m->assertSeeInHtml('URGENTE', false);

            return true;
        });
    }
}
