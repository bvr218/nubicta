<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Seguimiento del certificado de retención que un cliente debe expedirnos por un año gravable. */
class RetentionCertificate extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['pendiente' => 'Pendiente', 'solicitado' => 'Solicitado', 'recibido' => 'Recibido'];

    protected $guarded = [];

    protected $casts = ['requested_at' => 'datetime', 'received_at' => 'datetime', 'certified_amount' => 'float', 'year' => 'integer'];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
