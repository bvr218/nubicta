<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Aviso al administrador de que alguien pide un permiso. */
class PermissionRequestedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $requesterName,
        public string $actionLabel,
        public string $moduleLabel,
        public ?string $screenUrl,
        public ?string $roleEditUrl,
        public string $fromEmail,
        public ?string $fromName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromEmail, $this->fromName ?: config('app.name')),
            subject: "{$this->requesterName} pide permiso para {$this->actionLabel} en {$this->moduleLabel}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.permission-requested');
    }
}
