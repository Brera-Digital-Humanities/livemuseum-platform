<?php namespace Quivi\Poi\Models;

use Model;

class PoiReport extends Model
{
    public const REASONS = [
        'wrong_location' => 'Posizione errata',
        'wrong_information' => 'Informazioni errate',
        'duplicate' => 'Scheda duplicata',
        'other' => 'Altro',
    ];

    public $table = 'quivi_poi_reports';

    public $belongsTo = [
        'poi' => [Poi::class, 'key' => 'poi_id'],
    ];

    public function getReasonLabelAttribute(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }
}
