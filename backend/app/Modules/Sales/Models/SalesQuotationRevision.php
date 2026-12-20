<?php

namespace App\Modules\Sales\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class SalesQuotationRevision extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Revisions are append-only.'));
        static::deleting(fn () => throw new LogicException('Revisions are append-only.'));
    }
}
