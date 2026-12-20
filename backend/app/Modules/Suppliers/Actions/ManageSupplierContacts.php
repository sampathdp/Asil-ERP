<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierContact;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Supplier contacts. Every operation locks the supplier row first, so two
 * concurrent changes of the primary contact are serialised; the generated-
 * column unique index is the database-level backstop for "one active primary".
 *
 * An inactive contact keeps its record (historical documents may name it) but
 * cannot be primary: deactivating the primary contact clears the flag.
 */
final class ManageSupplierContacts
{
    private const FIELDS = ['name', 'designation', 'department', 'email', 'mobile', 'office_phone', 'whatsapp_number', 'notes'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Supplier $supplier, array $data, bool $makePrimary): SupplierContact
    {
        return DB::transaction(function () use ($supplier, $data, $makePrimary): SupplierContact {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            $contact = new SupplierContact($this->attributes($data));
            $contact->supplier_id = $supplier->id;
            $contact->is_primary = false;
            $contact->is_active = true;
            $contact->save();

            $hasPrimary = $supplier->contacts()->where('is_primary', true)->where('is_active', true)->exists();
            if ($makePrimary || ! $hasPrimary) {
                $this->promote($supplier, $contact);
            }

            $this->audit->record('supplier_contact.created', 'suppliers', $supplier, [], $contact->only([...self::FIELDS, 'is_primary']), ['contact' => $contact->ulid]);

            return $contact->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SupplierContact $contact, array $data): SupplierContact
    {
        return DB::transaction(function () use ($contact, $data): SupplierContact {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($contact->supplier_id);
            $contact = SupplierContact::query()->lockForUpdate()->findOrFail($contact->id);

            $contact->fill($this->attributes($data));
            $contact->save();

            $changes = Arr::except($contact->getChanges(), ['updated_at']);
            if ($changes !== []) {
                $this->audit->record('supplier_contact.updated', 'suppliers', $supplier, array_intersect_key($contact->getPrevious(), $changes), $changes, ['contact' => $contact->ulid]);
            }

            return $contact->refresh();
        });
    }

    public function setPrimary(SupplierContact $contact): SupplierContact
    {
        return DB::transaction(function () use ($contact): SupplierContact {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($contact->supplier_id);
            $contact = SupplierContact::query()->lockForUpdate()->findOrFail($contact->id);

            if (! $contact->is_active) {
                throw new BusinessRuleViolation('An inactive contact cannot be the primary contact. Activate it first.', 'CONTACT_INACTIVE');
            }

            $previous = $supplier->contacts()->where('is_primary', true)->where('is_active', true)->first();
            $this->promote($supplier, $contact);

            $this->audit->record('supplier_contact.primary_changed', 'suppliers', $supplier,
                ['primary_contact' => $previous?->ulid], ['primary_contact' => $contact->ulid], ['contact' => $contact->ulid]);

            return $contact->refresh();
        });
    }

    public function setActive(SupplierContact $contact, bool $active): SupplierContact
    {
        return DB::transaction(function () use ($contact, $active): SupplierContact {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($contact->supplier_id);
            $contact = SupplierContact::query()->lockForUpdate()->findOrFail($contact->id);

            if ($contact->is_active === $active) {
                return $contact;
            }

            $wasPrimary = $contact->is_primary;
            $contact->is_active = $active;
            if (! $active) {
                $contact->is_primary = false;
            }
            $contact->save();

            $this->audit->record(
                $active ? 'supplier_contact.activated' : 'supplier_contact.deactivated',
                'suppliers', $supplier, [], ['was_primary' => $wasPrimary && ! $active], ['contact' => $contact->ulid],
            );

            return $contact->refresh();
        });
    }

    private function promote(Supplier $supplier, SupplierContact $contact): void
    {
        // Clear the current primary first, then set the new one (same transaction).
        $supplier->contacts()->where('is_primary', true)->where('id', '!=', $contact->id)->update(['is_primary' => false]);
        $contact->is_primary = true;
        $contact->save();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private function attributes(array $data): array
    {
        $attributes = [];
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            $attributes[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        return $attributes;
    }
}
