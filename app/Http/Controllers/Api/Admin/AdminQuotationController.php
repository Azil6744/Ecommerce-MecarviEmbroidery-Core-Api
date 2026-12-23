<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Exceptions\OrderRuleException;
use App\Models\EcommerceQuotation;
use App\Services\QuotationService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminQuotationController extends Controller
{
    // Checked by extension because embroidery files (dst, emb, pes...) have no known mime type.
    // Web pages and SVG are left out: they can carry scripts and would run on the site itself.
    public const FILE_RULES = 'required|file|max:20480|extensions:jpg,jpeg,png,webp,gif,pdf,ai,eps,psd,tif,tiff,doc,docx,xls,xlsx,csv,txt,zip,dst,emb,pes,exp,jef,vp3,hus,xxx';

    public const FILE_MESSAGES = [
        'file.required' => 'Please choose a file.',
        'file.max' => 'The file is too large. The limit is 20 MB.',
        'file.uploaded' => 'The file could not be uploaded. The limit is 20 MB.',
        'file.extensions' => 'This file type cannot be attached. Use an image, PDF, Office, zip, design or embroidery file.',
    ];

    /**
     * Get all quotations
     */
    public function index(Request $request)
    {
        $query = EcommerceQuotation::with(['product', 'user:id,name,email'])->latest();

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = '%' . mb_strtolower(trim((string) $request->search)) . '%';
            $query->where(function ($q) use ($search) {
                foreach (['quote_number', 'customer_name', 'customer_email', 'contact_email', 'company_name'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$search]);
                }
            });
        }

        $perPage = min(max((int) $request->get('per_page', 20), 1), 100);
        $quotations = $query->paginate($perPage);

        return response()->json($quotations);
    }

    /**
     * Show quotation details
     */
    public function show(EcommerceQuotation $quotation)
    {
        return response()->json($quotation->load(['product', 'user:id,name,email']));
    }

    /**
     * Update quotation status
     */
    public function updateStatus(Request $request, EcommerceQuotation $quotation)
    {
        $request->validate([
            'status' => 'required|string|in:pending,quoted,approved,accepted,declined,rejected,expired,cancelled,revision_requested',
        ]);

        $previous = strtolower((string) $quotation->status);
        $status = QuotationService::status($request->status);
        if ($previous === 'accepted' && $status !== 'accepted' && ! empty($quotation->metadata['order_id'])) {
            throw new OrderRuleException("This quote was accepted and is now order {$quotation->metadata['order_number']}. Change the order instead.");
        }
        if ($status === 'accepted' && $previous !== 'accepted') {
            [$quotation] = app(QuotationService::class)->accept($quotation);

            return response()->json($quotation->load(['product', 'user:id,name,email']));
        }

        $meta = $quotation->metadata ?? [];
        $timeline = $meta['timeline'] ?? [];

        if ($previous !== $status) {
            if ($status === 'declined') {
                $timeline[] = [
                    'title' => 'Quote Declined',
                    'date' => now()->format('M d, Y h:i A'), 'at' => now()->toIso8601String(),
                    'description' => 'Quote marked as declined',
                    'iconType' => 'decline',
                ];
            } elseif ($status === 'revision_requested') {
                $timeline[] = [
                    'title' => 'Revision Requested',
                    'date' => now()->format('M d, Y h:i A'), 'at' => now()->toIso8601String(),
                    'description' => 'Revision requested on quote',
                    'iconType' => 'request',
                ];
            }
            $meta['timeline'] = $timeline;
        }

        $quotation->update([
            'status' => $status,
            'metadata' => $meta,
        ]);
        $loaded = $quotation->load(['product', 'user:id,name,email']);

        return response()->json($loaded);
    }

    /**
     * Store one file attached in the Quote Builder. The builder saves the returned
     * details with the quote when it is sent.
     */
    public function uploadAttachment(Request $request, EcommerceQuotation $quotation)
    {
        $request->validate(['file' => self::FILE_RULES], self::FILE_MESSAGES);

        $file = $request->file('file');
        $path = $file->storeAs(
            'quote-attachments/' . $quotation->id,
            Str::uuid() . '.' . strtolower($file->getClientOriginalExtension()),
            'public'
        );
        if (! $path) {
            return response()->json(['success' => false, 'message' => 'The file could not be saved. Please try again.'], 500);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => 'att-' . Str::random(12),
                'name' => $file->getClientOriginalName(),
                // Relative on purpose: the admin site and both panels serve /storage themselves.
                'url' => '/storage/' . $path,
                'uploadedAt' => now()->format('M j, Y'),
            ],
        ], 201);
    }

    /**
     * Send quote response to user
     */
    public function sendQuote(Request $request, EcommerceQuotation $quotation)
    {
        $validated = $request->validate([
            'quote_price' => 'required|numeric|min:0.01|max:9999999',
            'quote_details' => 'nullable|string',
            'valid_until' => 'nullable|date|after_or_equal:today',
            'metadata' => 'nullable|array',
        ], [
            'quote_price.min' => 'Enter a price before sending the quote.',
            'valid_until.after_or_equal' => 'The "valid until" date is in the past. Choose a later date before sending the quote.',
        ]);
        if (! empty($quotation->metadata['order_id'])) {
            throw new OrderRuleException("This quote was accepted and is now order {$quotation->metadata['order_number']}. Its price can no longer change.");
        }

        // Only the builder's own data comes from the page; history, version and the like are kept here.
        $meta = array_merge($quotation->metadata ?? [], array_intersect_key($validated['metadata'] ?? [], ['builder_data' => 1]));
        $meta['last_quoted_at'] = now()->toIso8601String();

        $previousPrice = (float) ($quotation->quote_price ?? $quotation->total_estimated ?? 0);
        $currentVersion = (int) ($meta['version'] ?? 1);
        $isRevision = strtolower((string) $quotation->status) === 'revision_requested' || !empty($meta['latest_revision_request']) || !empty($quotation->quote_price);

        $newVersion = $isRevision ? ($currentVersion + 1) : $currentVersion;
        $meta['version'] = $newVersion;
        $meta['previous_price'] = $previousPrice;

        $history = $meta['revision_history'] ?? [];
        $history[] = [
            'version' => $newVersion,
            'updated_at' => now()->toIso8601String(),
            'updated_by' => 'admin',
            'quote_price' => (float) $validated['quote_price'],
            'notes' => $validated['quote_details'] ?? null,
            'previous_price' => $previousPrice,
        ];
        $meta['revision_history'] = $history;

        $timeline = $meta['timeline'] ?? [];
        $timeline[] = [
            'title' => $newVersion > 1 ? ('Admin Updated Quote (v' . $newVersion . ')') : 'Admin Provided Quote',
            'date' => now()->format('M d, Y h:i A'), 'at' => now()->toIso8601String(),
            'description' => ($validated['quote_details'] ?? null) ?: ('Admin has prepared quote for $' . number_format((float) $validated['quote_price'], 2)),
            'iconType' => 'admin',
        ];
        $meta['timeline'] = $timeline;

        $updateData = [
            'quote_price' => $validated['quote_price'],
            'quote_details' => $validated['quote_details'] ?? $quotation->quote_details,
            'status' => 'quoted',
            'quoted_at' => now(),
            'metadata' => $meta,
        ];

        if (!empty($validated['valid_until'])) {
            $updateData['valid_until'] = $validated['valid_until'];
        } elseif (! $quotation->valid_until || $quotation->valid_until->copy()->endOfDay()->isPast()) {
            $updateData['valid_until'] = now()->addDays(14)->toDateString();
        }

        $quotation->update($updateData);
        $loaded = $quotation->load(['product', 'user:id,name,email']);

        // Send email notification to user
        try {
            $email = $loaded->contact_email ?: $loaded->customer_email ?: optional($loaded->user)->email;
            if ($email) {
                app(\App\Services\EmailNotificationService::class)->sendEvent('quote_ready', [
                    'customer_name' => $loaded->customer_name ?: 'Customer',
                    'customer_email' => $email,
                    'quote_number' => $loaded->quote_number,
                    'total_amount' => '$' . number_format((float) $loaded->quote_price, 2),
                    'site_name' => config('app.name', 'Mecarvi Embroidery'),
                ], $email);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending quote sent email: ' . $e->getMessage());
        }

        return response()->json($loaded);
    }

    /**
     * Delete quotation
     */
    public function destroy(EcommerceQuotation $quotation)
    {
        if (! empty($quotation->metadata['order_id'])) {
            throw new OrderRuleException("This quote was accepted and is now order {$quotation->metadata['order_number']}, so it cannot be deleted.");
        }
        $quotation->delete();

        return response()->json(['success' => true, 'message' => 'Quotation deleted successfully']);
    }
}