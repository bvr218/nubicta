<?php

namespace App\Mail;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Aviso semanal de la reserva de impuestos: "Esta semana separa $X para la DIAN". */
class TaxReserveWeeklyMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Company $company, public array $summary, public string $fromEmail, public ?string $fromName = null) {}

    public static function money(float $v): string
    {
        return '$'.number_format(round($v), 0, ',', '.');
    }

    public function envelope(): Envelope
    {
        $name = $this->company->business_name;

        return new Envelope(
            from: new Address($this->fromEmail, $this->fromName ?: config('app.name')),
            subject: $this->summary['missing'] > 0 ? 'Esta semana separa '.self::money($this->summary['missing'])." para la DIAN — $name" : "Reserva de impuestos al día — $name",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.tax-reserve-weekly', with: ['s' => $this->summary, 'url' => url('/contabilidad/reserva-impuestos')]);
    }
}
