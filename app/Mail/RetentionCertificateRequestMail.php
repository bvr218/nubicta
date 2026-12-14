<?php

namespace App\Mail;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Solicitud a un cliente del certificado de las retenciones que le practicó a la empresa en el año. */
class RetentionCertificateRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?Company $company,
        public int $year,
        public array $row,
        public string $body,
        public string $fromEmail,
        public ?string $fromName = null,
    ) {}

    public function envelope(): Envelope
    {
        $nit = $this->company?->nit ? " NIT {$this->company->nit}".($this->company->dv !== null && $this->company->dv !== '' ? "-{$this->company->dv}" : '') : '';

        return new Envelope(
            from: new Address($this->fromEmail, $this->fromName ?: config('app.name')),
            replyTo: $this->company?->email ? [new Address($this->company->email, $this->fromName)] : [],
            subject: "Solicitud certificado de retención {$this->year} - {$this->fromName}{$nit}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.retention-certificate-request');
    }
}
