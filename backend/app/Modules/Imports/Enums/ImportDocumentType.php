<?php

namespace App\Modules\Imports\Enums;

enum ImportDocumentType: string
{
    case CommercialInvoice = 'commercial_invoice';
    case PackingList = 'packing_list';
    case BillOfLading = 'bill_of_lading';
    case AirwayBill = 'airway_bill';
    case CustomsDeclaration = 'customs_declaration';
    case CustomsAssessment = 'customs_assessment';
    case PaymentReceipt = 'payment_receipt';
    case FreightInvoice = 'freight_invoice';
    case InsuranceDocument = 'insurance_document';
    case ClearingAgentInvoice = 'clearing_agent_invoice';
    case InspectionCertificate = 'inspection_certificate';
    case Other = 'other';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
