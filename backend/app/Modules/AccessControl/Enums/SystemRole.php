<?php

namespace App\Modules\AccessControl\Enums;

/**
 * Roles that always exist. Their names are stable identifiers and cannot be
 * changed or deleted; their permission sets (except Super Admin, which
 * implicitly has every permission) can be adjusted by administrators.
 * Default permission sets are applied by the RolesAndPermissionsSeeder.
 */
enum SystemRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Manager = 'manager';
    case Cashier = 'cashier';
    case SalesRepresentative = 'sales_representative';
    case BusinessPartner = 'business_partner';

    public function displayName(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin / Owner',
            self::Admin => 'Admin',
            self::Manager => 'Manager',
            self::Cashier => 'Cashier',
            self::SalesRepresentative => 'Sales Representative',
            self::BusinessPartner => 'Business Partner',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Owner account. Has every permission, including managing other Super Admins.',
            self::Admin => 'Full administration of users, roles, branches and settings.',
            self::Manager => 'Day-to-day operational management and oversight.',
            self::Cashier => 'Counter sales, receipts and collections.',
            self::SalesRepresentative => 'Field sales. Access limited to own shops and orders.',
            self::BusinessPartner => 'Investor / partner. Access limited to own financial statements.',
        };
    }
}
