<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class TaxDeadline extends Model
{
    use BelongsToCompany;

    public const OBLIGATIONS = ['iva' => 'IVA', 'retencion' => 'Retención en la fuente', 'renta' => 'Renta', 'exogena' => 'Información exógena', 'ica' => 'ICA', 'otro' => 'Otra obligación'];

    public const STATUSES = ['pendiente' => 'Pendiente', 'presentada' => 'Presentada', 'pagada' => 'Presentada y pagada', 'no_aplica' => 'No aplica'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['period_from' => 'date', 'period_to' => 'date', 'due_date' => 'date', 'confirmed' => 'boolean', 'generated' => 'boolean',
        'declared' => 'array', 'alerted' => 'array', 'filed_at' => 'datetime'];
}
