<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Shared\Casts\MoneyCast;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Enums\PaymentMethod;
use App\Modules\Suppliers\Enums\PaymentTermsType;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One version of a supplier's commercial terms, in force from effective_from.
 * Append-only: a change inserts a new row. A purchase document stores the id
 * of the row that applied when it was created or confirmed.
 *
 * @property int $id
 * @property string $ulid
 * @property int $supplier_id
 * @property Carbon $effective_from
 * @property PaymentTermsType $payment_terms_type
 * @property int|null $credit_period_days
 * @property Money|null $credit_limit
 * @property int|null $payment_due_days
 * @property string $currency_code
 * @property PaymentMethod|null $default_payment_method
 * @property string|null $payment_instructions
 * @property string|null $payment_terms_notes
 * @property string|null $delivery_terms
 * @property string|null $general_conditions
 * @property string|null $internal_remarks
 * @property string|null $change_reason
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read Supplier $supplier
 */
class SupplierTerms extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $table = 'supplier_terms';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Supplier terms are append-only; insert a new version.'));
        static::deleting(fn () => throw new LogicException('Supplier terms are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'payment_terms_type' => PaymentTermsType::class,
            'default_payment_method' => PaymentMethod::class,
            'credit_period_days' => 'integer',
            'payment_due_days' => 'integer',
            'credit_limit' => MoneyCast::class.':currency_code',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function author(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'created_by');
    }
}
