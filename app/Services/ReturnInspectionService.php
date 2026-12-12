<?php

namespace App\Services;

use App\Exceptions\ReturnRefundException;
use App\Models\EcommerceReturn;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Return Inspection popup: what it shows about a received return, and saving the full report
 * (per-product findings + checklist + evidence, then the overall result and recommendation).
 * Conditions, locations, dispositions and actions are lists of Settings > Variables > Returns (AdminFormOptions).
 */
class ReturnInspectionService
{
    public const CHECKLIST = [
        'correct_product' => 'Correct product received',
        'correct_quantity' => 'Correct quantity received',
        'correct_size_color' => 'Correct size and color',
        'no_alterations' => 'Free from unauthorized alterations',
        'no_wear' => 'Free from signs of wear or use',
        'no_stains' => 'Free from stains or contamination',
        'no_damage' => 'Free from physical damage',
        'embroidery_quality' => 'Embroidery quality meets standards',
        'original_packaging' => 'Original packaging included',
        'original_tags' => 'Original tags and labels included',
        'accessories_included' => 'All accessories and components included',
    ];

    public const ISSUE_VERIFIED = [
        'confirmed' => 'Confirmed',
        'partially_confirmed' => 'Partially Confirmed',
        'not_confirmed' => 'Not Confirmed',
        'unable_to_verify' => 'Unable to Verify',
    ];

    public const RESULTS = [
        'passed' => 'Passed Inspection',
        'partially_passed' => 'Partially Passed Inspection',
        'failed' => 'Failed Inspection',
        'further_review' => 'Further Review Required',
    ];

    public const MAX_FILES = 10;

    /** The popup's dropdown lists from Variables, read once per request (the returns list builds a payload per row). */
    protected static function lists(): array
    {
        $cache = request()->attributes;
        if (! $cache->has('return_inspection_lists')) {
            $cache->set('return_inspection_lists', [
                'conditions' => AdminFormOptions::names('return_conditions'),
                'locations' => AdminFormOptions::names('return_inspection_locations'),
                'dispositions' => AdminFormOptions::names('return_dispositions'),
                'actions' => AdminFormOptions::names('return_recommended_actions'),
            ]);
        }

        return $cache->get('return_inspection_lists');
    }

    /** Everything the popup needs. Staff also get the option lists' inspector names. */
    public static function payload(EcommerceReturn $return, bool $forStaff, ?User $actor = null): array
    {
        $return->loadMissing('order.items.product');
        $order = $return->order;
        $byId = $order ? $order->items->keyBy('id') : collect();

        $products = [];
        foreach (array_values((array) ($return->return_items ?: [])) as $idx => $it) {
            // Items declined when the return was approved were never sent back.
            if (($it['decision'] ?? null) === 'declined') {
                continue;
            }
            $oid = ! empty($it['order_item_id']) ? (int) $it['order_item_id'] : null;
            $orig = $oid ? $byId->get($oid) : null;
            $opts = $orig ? (is_array($orig->product_options) ? $orig->product_options : (json_decode((string) $orig->product_options, true) ?: [])) : [];
            $pick = function (array $keys) use ($opts, $it) {
                foreach ($keys as $k) {
                    $v = $it[$k] ?? $opts[$k] ?? null;
                    if (is_array($v)) {
                        $v = reset($v);
                    }
                    if (is_scalar($v) && trim((string) $v) !== '') {
                        return trim((string) $v);
                    }
                }

                return null;
            };
            $images = $orig?->product?->images;
            $products[] = [
                'key' => self::itemKey($it, $idx),
                'orderItemId' => $oid,
                'name' => $orig?->product_name ?? $it['product_name'] ?? $it['productName'] ?? $it['name'] ?? ('Item ' . ($idx + 1)),
                'sku' => $orig?->product_sku ?? $it['product_sku'] ?? $it['sku'] ?? '',
                'size' => $pick(['size', 'Size', 'size_label']),
                'color' => $pick(['color', 'Color', 'product_color']),
                'image' => $orig?->product?->image_url ?: (is_array($images) ? ($images[0] ?? null) : null) ?: ($it['image'] ?? ''),
                'approvedQty' => (int) ($it['quantity'] ?? $it['qty'] ?? 1),
            ];
        }

        $customerImages = [];
        foreach ((array) ($return->evidence_urls ?: []) as $ev) {
            $url = is_string($ev) ? $ev : (is_array($ev) ? ($ev['url'] ?? '') : '');
            if ($url !== '') {
                $customerImages[] = $url;
            }
        }

        // Stored files may be saved as site-relative paths: every app needs a full URL.
        $report = $return->inspection_report ?: null;
        if ($report) {
            foreach ((array) ($report['products'] ?? []) as $k => $p) {
                $report['products'][$k]['evidence'] = array_map(fn ($e) => array_merge((array) $e, ['url' => self::absolute((string) ($e['url'] ?? ''))]), (array) ($p['evidence'] ?? []));
            }
        }
        $customerImages = array_map(fn ($u) => self::absolute($u), $customerImages);

        $lists = self::lists();
        $data = [
            'returnId' => (string) $return->id,
            'orderNumber' => $return->order_number ?: $order?->order_number,
            'returnRequestId' => $return->return_number,
            'requestDate' => optional($return->requested_at ?: $return->created_at)->toIso8601String(),
            'receivedDate' => optional($return->received_at)->toIso8601String(),
            'rmaNumber' => $return->rma_number ?: $return->return_number,
            'returnReason' => $return->reason,
            'returnDescription' => $return->customer_explanation ?: $return->customer_notes,
            'customerImages' => $customerImages,
            'products' => $products,
            'report' => $report,
            // Once submitted the inspection is view only (user rule, 2026-12-07).
            'canInspect' => $forStaff && $return->received_at && empty($return->inspection_report) && ! ReturnRefundService::isClosed($return) && ! ReturnRefundService::isDirect($return),
            'options' => [
                'checklist' => collect(self::CHECKLIST)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'conditions' => $lists['conditions'],
                'locations' => $lists['locations'],
                'issueVerified' => collect(self::ISSUE_VERIFIED)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'results' => collect(self::RESULTS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'dispositions' => $lists['dispositions'],
                'actions' => $lists['actions'],
            ],
        ];

        if ($forStaff) {
            $data['options']['inspectors'] = self::inspectors($actor, $return);
        }

        return $data;
    }

    /** Staff names for "Inspected By": the signed-in staff member first. */
    protected static function inspectors(?User $actor, EcommerceReturn $return): array
    {
        static $staff = null;
        $names = $staff ??= rescue(fn () => User::query()
            ->whereIn('role', ['super_admin', 'superadmin', 'owner', 'admin', 'editor', 'staff'])
            ->orderBy('name')->limit(100)->pluck('name')->all(), [], false);
        $saved = $return->inspection_report['inspected_by'] ?? null;

        return array_values(array_unique(array_filter(array_merge([$actor?->name, $saved], $names), fn ($n) => is_string($n) && trim($n) !== '')));
    }

    /** A full URL for a stored file (paths like /storage/... get the API's own address). */
    public static function absolute(string $url): string
    {
        return str_starts_with($url, '/') && ! str_starts_with($url, '//') ? rtrim((string) config('app.url'), '/') . $url : $url;
    }

    public static function itemKey(array $item, int $idx): string
    {
        return ! empty($item['order_item_id']) ? 'oi-' . (int) $item['order_item_id'] : 'item-' . ($idx + 1);
    }

    /** "pass" when nothing failed, "fail" when nothing passed, otherwise "partial". */
    public static function score(array $checklist): string
    {
        $values = array_values($checklist);
        $fails = count(array_filter($values, fn ($v) => $v === 'fail'));
        $passes = count(array_filter($values, fn ($v) => $v === 'pass'));
        if ($fails === 0) {
            return 'pass';
        }

        return $passes === 0 ? 'fail' : 'partial';
    }

    /**
     * Validate the submitted report and store new evidence files.
     * Returns [report, items-with-results, all evidence urls].
     */
    public static function build(Request $request, EcommerceReturn $return, ?User $actor): array
    {
        $report = json_decode((string) $request->input('report'), true);
        if (! is_array($report)) {
            throw ValidationException::withMessages(['report' => 'The inspection form could not be read.']);
        }

        $items = array_values((array) ($return->return_items ?: []));
        $keys = array_map(fn ($it, $i) => self::itemKey($it, $i), $items, array_keys($items));
        if (! $keys) {
            throw new ReturnRefundException('This return has no items to inspect.', 'no_items');
        }

        $lists = self::lists();
        $v = Validator::make($report, [
            'issue_verified' => 'required|in:' . implode(',', array_keys(self::ISSUE_VERIFIED)),
            'inspected_by' => 'required|string|max:120',
            'inspection_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'inspection_time' => 'required|date_format:H:i',
            'result' => 'required|in:' . implode(',', array_keys(self::RESULTS)),
            'disposition' => ['required', 'string', Rule::in($lists['dispositions'])],
            'recommended_action' => ['required', 'string', Rule::in($lists['actions'])],
            'details' => 'required|string|max:2000',
            'products' => 'required|array',
        ], [], [
            'issue_verified' => 'Customer Reported Issue Verified',
            'inspected_by' => 'Inspected By',
            'inspection_date' => 'Inspection Date',
            'inspection_time' => 'Inspection Time',
            'result' => 'Inspection Result',
            'disposition' => 'Product Disposition',
            'recommended_action' => 'Recommended Action',
            'details' => 'Recommendation Details',
        ]);
        $v->validate();

        $previous = (array) (($return->inspection_report ?: [])['products'] ?? []);
        $products = [];
        $allEvidence = [];
        foreach ($items as $idx => $it) {
            if (($it['decision'] ?? null) === 'declined') {
                continue;
            }
            $key = $keys[$idx];
            $name = $it['product_name'] ?? $it['productName'] ?? $it['name'] ?? ('Product ' . ($idx + 1));
            $p = (array) ($report['products'][$key] ?? []);
            $approved = (int) ($it['quantity'] ?? $it['qty'] ?? 1);

            Validator::make($p, [
                'received_qty' => 'required|integer|min:0|max:' . $approved,
                'condition' => ['required', 'string', Rule::in($lists['conditions'])],
                'location' => ['required', 'string', Rule::in($lists['locations'])],
                'description' => 'required|string|max:2000',
                'notes' => 'nullable|string|max:2000',
                'checklist' => 'required|array',
                'checklist.*' => 'in:pass,fail,na',
                'evidence' => 'nullable|array',
            ], [
                'required' => "{$name}: :attribute is required.",
                'max' => "{$name}: :attribute may not be more than :max.",
            ], [
                'received_qty' => 'Actual Received Quantity',
                'condition' => 'Received Product Condition',
                'location' => 'Inspection Location',
                'description' => 'Inspection Description',
            ])->validate();

            $checklist = [];
            foreach (array_keys(self::CHECKLIST) as $ck) {
                $val = $p['checklist'][$ck] ?? null;
                if (! in_array($val, ['pass', 'fail', 'na'], true)) {
                    throw ValidationException::withMessages(['checklist' => "{$name}: answer every checklist item (" . self::CHECKLIST[$ck] . ').']);
                }
                $checklist[$ck] = $val;
            }

            // Only files this report already stored may be kept; new ones are uploaded now.
            $known = collect((array) ($previous[$key]['evidence'] ?? []))->keyBy(fn ($e) => self::absolute((string) ($e['url'] ?? '')));
            $evidence = collect((array) ($p['evidence'] ?? []))
                ->map(fn ($e) => is_array($e) ? ($e['url'] ?? null) : $e)
                ->map(fn ($url) => is_string($url) ? self::absolute($url) : null)
                ->filter(fn ($url) => $url && $known->has($url))
                ->map(fn ($url) => $known->get($url))
                ->values()->all();

            $files = $request->file('evidence_' . $key) ?? [];
            $files = is_array($files) ? $files : [$files];
            if (count($evidence) + count($files) > self::MAX_FILES) {
                throw ValidationException::withMessages(['evidence' => "{$name}: upload at most " . self::MAX_FILES . ' files.']);
            }
            foreach ($files as $file) {
                Validator::make(['file' => $file], ['file' => 'file|mimes:jpg,jpeg,png,webp,gif,mp4,mov,webm|max:51200'], [
                    'mimes' => "{$name}: evidence must be an image or a video (jpg, png, webp, gif, mp4, mov, webm).",
                    'max' => "{$name}: each evidence file must be under 50 MB.",
                ])->validate();
                $path = $file->store('returns/inspection', 'public');
                $evidence[] = [
                    'url' => self::absolute('/storage/' . $path),
                    'name' => $file->getClientOriginalName(),
                    'type' => str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'image',
                ];
            }
            if (! $evidence) {
                throw ValidationException::withMessages(['evidence' => "{$name}: add at least one inspection image or video."]);
            }

            $products[$key] = [
                'received_qty' => (int) $p['received_qty'],
                'condition' => $p['condition'],
                'location' => $p['location'],
                'description' => trim($p['description']),
                'notes' => trim((string) ($p['notes'] ?? '')),
                'evidence' => $evidence,
                'checklist' => $checklist,
                'score' => self::score($checklist),
            ];
            $allEvidence = array_merge($allEvidence, array_column($evidence, 'url'));

            $items[$idx] = array_merge($it, [
                'conditionStatus' => $p['condition'],
                'conditionNote' => trim($p['description']),
                'accepted_qty' => (int) $p['received_qty'],
            ]);
        }

        $saved = [
            'products' => $products,
            'issue_verified' => $report['issue_verified'],
            'inspected_by' => trim($report['inspected_by']),
            'inspection_date' => $report['inspection_date'],
            'inspection_time' => $report['inspection_time'],
            'result' => $report['result'],
            'disposition' => $report['disposition'],
            'recommended_action' => $report['recommended_action'],
            'details' => trim($report['details']),
            'submitted_at' => now()->toIso8601String(),
            'submitted_by' => $actor?->name,
        ];

        return [$saved, $items, $allEvidence];
    }
}
