<?php

namespace App\Services;

use App\Models\SiteSetting;
use App\Models\TaxRate;
use App\Models\VariableSetting;

/**
 * Dropdown options and text templates the admin manages instead of them being written in code:
 * lists and templates come from Settings > Variables, taxes from Settings > Tax Configuration.
 * To make another dropdown editable: add its type here, seed it, and add a sub-tab in VariableSettingsDashboard.tsx.
 */
class AdminFormOptions
{
    /** type => [group (the tab in Variables), options to start with] */
    public const LISTS = [
        'payment_terms' => ['finance', ['Due on Receipt', 'Net 7 Days', 'Net 15 Days', 'Net 30 Days', 'Net 45 Days', 'Net 60 Days']],
        'payment_methods' => ['finance', ['Cash', 'Check', 'Bank Wire / ACH', 'Credit Card', 'Debit Card', 'PayPal', 'Other']],
        'fulfillment_methods' => ['invoices', ['Shipping', 'Local Pickup', 'Local Delivery', 'Digital Delivery']],
        'credit_reasons' => ['credit_memos', ['Product Return', 'Damaged Item', 'Wrong Item Sent', 'Pricing Adjustment', 'Service Issue', 'Goodwill Credit', 'Other']],
        'return_conditions' => ['returns', ['New / Unused', 'Like New', 'Good', 'Used', 'Damaged', 'Defective', 'Wrong Item', 'Missing Parts']],
        'return_inspection_locations' => ['returns', ['Main Warehouse – Returns Dept', 'South Warehouse – Returns Dept', 'North Warehouse – Returns Dept', 'Production Facility – QC']],
        'return_dispositions' => ['returns', ['Return to Inventory', 'Restock as Open Box', 'Send for Repair / Rework', 'Return to Vendor', 'Donate', 'Dispose / Scrap', 'Hold for Review']],
        'return_recommended_actions' => ['returns', ['Issue Full Refund', 'Issue Partial Refund', 'Send Replacement', 'Issue Store Credit', 'Decline Refund', 'Escalate for Review']],
        'membership_ban_reasons' => ['memberships', ['Policy Violation', 'Fraudulent Activity', 'Unauthorized Use of Benefits', 'Payment Abuse / Chargebacks', 'Abusive Behavior', 'Spam or Misuse', 'Other']],
        'membership_inactive_reasons' => ['memberships', ['Temporary Restriction', 'Policy Review', 'Payment Issue', 'Account Verification Pending', 'Customer Request', 'Other']],
        'membership_reactivation_reasons' => ['memberships', ['Issue Resolved', 'Review Completed', 'Payment Received', 'Appeal Approved', 'Customer Request', 'Other']],
        'contract_types' => ['contracts', ['Service Contract', 'Sales Agreement', 'Service Agreement', 'Supply Agreement', 'Master Services Agreement']],
        'contract_billing_frequencies' => ['contracts', ['One-Time', 'Monthly', 'Quarterly', 'Milestone-Based', 'Annual']],
        'contract_document_types' => ['contracts', ['Contract', 'Scope of Work', 'Terms & Conditions', 'Pricing Schedule', 'Addendum', 'Amendment', 'Other']],
        'contract_note_types' => ['contracts', ['General', 'Follow Up', 'Payment Discussion', 'Internal Review', 'Client Request']],
        'contract_contact_methods' => ['contracts', ['Email', 'Phone', 'Meeting', 'Text Message', 'Letter']],
        'message_categories' => ['messages', ['Shipping & Delivery', 'Product Inquiry', 'Order Modification', 'Artwork & Design', 'Product Availability', 'Billing & Payments', 'Returns & Refunds', 'Account Support', 'General']],
        'message_priorities' => ['messages', ['Low', 'Medium', 'High', 'Urgent']],
        'live_chat_departments' => ['live_chat', ['Support', 'Sales', 'Embroidery Orders', 'Quotations', 'Returns', 'Billing', 'General']],
        'live_chat_ban_reasons' => ['live_chat', ['Abusive or Offensive Language', 'Spam or Advertising', 'Harassment of Staff', 'Fraudulent Activity', 'Repeated Off-topic Messages', 'Other']],
        'live_chat_ban_types' => ['live_chat', ['Permanent', '24 Hours', '7 Days', '30 Days']],
        'live_chat_note_types' => ['live_chat', ['General Note', 'Escalation', 'Follow Up', 'Order Issue', 'Billing', 'Complaint']],
        'live_chat_note_priorities' => ['live_chat', ['Low', 'Normal', 'High', 'Urgent']],
        'dispute_resolution_types' => ['disputes', ['Refund', 'Waive Charge', 'Credit', 'Account Adjustment', 'Gift Card Resolution', 'Affiliate Adjustment', 'Account Correction', 'Mecarvi Wallet Adjustment', 'Voucher Correction', 'Dispute Denied', 'Other Resolution']],
        'dispute_resolution_statuses' => ['disputes', ['Pending', 'In Progress', 'Completed', 'On Hold']],
        'dispute_refund_methods' => ['disputes', ['Original Payment Method', 'Mecarvi Wallet', 'Store Credit', 'Gift Card', 'Bank Transfer', 'Check']],
        'order_intake_types' => ['order_intake', ['Embroidery', 'Screen Printing', 'DTF Printing', 'Heat Transfer', 'Patches', 'Alteration / Repair', 'Other']],
    ];

    /** document type => [group, template kind => variable type]. The text is in extra_data.body. */
    public const TEMPLATES = [
        'invoice' => ['invoices', ['message' => 'invoice_messages', 'terms' => 'invoice_terms']],
        'estimate' => ['estimates', ['message' => 'estimate_messages', 'terms' => 'estimate_terms']],
        'credit_memo' => ['credit_memos', ['message' => 'credit_memo_messages']],
    ];

    /** Tax types used before taxes came from Tax Configuration. Only for reading documents saved with them. */
    public const LEGACY_TAXES = [
        ['value' => 'vat12', 'label' => 'VAT (12%)', 'short' => 'VAT 12%', 'rate' => 12],
        ['value' => 'sales8', 'label' => 'Sales Tax (8%)', 'short' => 'Sales Tax 8%', 'rate' => 8],
        ['value' => 'gst5', 'label' => 'GST (5%)', 'short' => 'GST 5%', 'rate' => 5],
    ];

    /** Active names of one list. `$keep` stays in the list even when it was removed (the value a saved record has). */
    public static function names(string $type, ?string $keep = null): array
    {
        $names = VariableSetting::query()->where('type', $type)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->pluck('name')
            ->map(fn ($n) => trim((string) $n))->filter()->unique()->values()->all();
        if (! $names) {
            $names = self::LISTS[$type][1] ?? [];
        }
        if ($keep !== null && $keep !== '' && ! in_array($keep, $names, true)) {
            $names[] = $keep;
        }

        return $names;
    }

    /** ['message' => [['id', 'name', 'body'], ...], 'terms' => [...]] for a document type. */
    public static function templates(string $docType): array
    {
        $types = self::TEMPLATES[$docType][1] ?? [];
        $rows = VariableSetting::query()->whereIn('type', array_values($types))->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('type');

        return array_map(fn ($type) => ($rows[$type] ?? collect())->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'body' => (string) ($r->extra_data['body'] ?? ''),
        ])->values()->all(), $types);
    }

    /** "No Tax" plus every active rate of Tax Configuration (only "No Tax" while taxes are switched off there). */
    public static function taxTypes(): array
    {
        $out = [['value' => 'none', 'label' => 'No Tax (0%)', 'short' => 'No Tax', 'name' => 'No Tax', 'rate' => 0.0]];
        $settings = SiteSetting::query()->first();
        $config = $settings?->tax_settings ? json_decode($settings->tax_settings, true) : null;
        if (! ($config['enable_taxes'] ?? $settings?->tax_enabled ?? true)) {
            return $out;
        }
        foreach (TaxRate::query()->where('is_active', true)->orderBy('state')->orderBy('id')->get() as $r) {
            $name = trim((string) $r->label) ?: trim($r->state . ' Sales Tax');
            if ($r->state && stripos($name, (string) $r->state) === false) {
                $name .= " - {$r->state}";
            }
            $pct = rtrim(rtrim(number_format((float) $r->rate, 3, '.', ''), '0'), '.');
            $out[] = ['value' => "tax_{$r->id}", 'label' => "{$name} ({$pct}%)", 'short' => "{$name} {$pct}%", 'name' => $name, 'rate' => (float) $r->rate];
        }

        return $out;
    }

    /** Days in a payment term: "Net 30 Days" 30, "2/10 Net 30" 30, "Due on Receipt" and "50% Deposit" 0. */
    public static function termDays(?string $term): int
    {
        return preg_match('/net\s*(\d+)/i', (string) $term, $m) || preg_match('/(\d+)\s*days?/i', (string) $term, $m) ? (int) $m[1] : 0;
    }
}
