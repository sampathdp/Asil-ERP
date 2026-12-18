<?php

namespace App\Modules\System\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $document_sequence_id
 * @property string $period_key
 * @property int $last_number
 */
class DocumentSequenceCounter extends Model
{
    protected $fillable = ['document_sequence_id', 'period_key', 'last_number'];

    protected function casts(): array
    {
        return ['last_number' => 'integer'];
    }
}
