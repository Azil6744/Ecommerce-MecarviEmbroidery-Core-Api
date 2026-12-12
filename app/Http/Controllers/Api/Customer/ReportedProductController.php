<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Admin\ProductReportController;
use App\Models\EcommerceOrder;
use App\Models\ProductReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ReportedProductController extends Controller
{
    /**
     * Reports belonging to the signed-in customer: linked by user id, or filed with the
     * account's email. Identity comes only from the session, never from request input.
     */
    private function ownedReports(Request $request): Builder
    {
        $user = $request->user();
        $email = strtolower(trim((string) ($user->email ?? '')));

        return ProductReport::query()->where(function ($q) use ($user, $email) {
            $q->where('user_id', $user->id);
            if ($email !== '') {
                $q->orWhereRaw('LOWER(customer_email) = ?', [$email]);
            }
        });
    }

    private function findOwnedReport(Request $request, $id): ProductReport
    {
        return $this->ownedReports($request)
            ->where(function ($q) use ($id) {
                $q->where('id', $id)
                    ->orWhere('report_code', $id)
                    ->orWhere('report_code', '#' . $id);
            })
            ->firstOrFail();
    }

    /**
     * The admin transform plus what the customer panel shows: the catalog photo of the product,
     * the ordered color / prices, one chronological conversation and the report timeline.
     */
    private function present(ProductReport $report): array
    {
        $data = ProductReportController::transformReport($report);

        $item = null;
        if ($report->order_number && $report->product_id) {
            $order = EcommerceOrder::where('order_number', ltrim((string) $report->order_number, '#'))->first();
            $item = $order?->items()->where('product_id', $report->product_id)->first();
        }
        $quantity = (int) ($item?->quantity ?? $report->quantity ?? 1);
        $unitPrice = $item ? (float) $item->unit_price : null;

        // The card shows the catalog photo; product_image is the customer's first defect photo.
        $data['catalog_image'] = $report->product?->image_url ?: $data['product_image'];
        $data['color'] = $item ? self::optionValue($item->product_options, 'color') : null;
        $data['quantity'] = $quantity;
        $data['unit_price'] = $unitPrice;
        $data['total'] = $item ? (float) ($item->total_price ?: $unitPrice * $quantity) : null;
        $data['reason_label'] = $data['reason_label'] ?? $data['issue'];
        $data['conversation'] = self::conversation($report);
        $data['timeline'] = self::timeline($report, $data['conversation']);
        $data['can_reply'] = $report->status !== ProductReport::STATUS_DISMISSED;

        return $data;
    }

    /** First option value whose key mentions $needle ("color", "Colour"…), searched one level deep. */
    private static function optionValue($options, string $needle): ?string
    {
        if (! is_array($options)) {
            return null;
        }
        foreach ($options as $key => $value) {
            if (is_string($key) && str_contains(strtolower($key), $needle) && is_scalar($value) && trim((string) $value) !== '') {
                return (string) $value;
            }
            if (is_array($value)) {
                $name = strtolower((string) ($value['name'] ?? $value['label'] ?? ''));
                if (str_contains($name, $needle) && isset($value['value']) && is_scalar($value['value'])) {
                    return (string) $value['value'];
                }
                if ($found = self::optionValue($value, $needle)) {
                    return $found;
                }
            }
        }

        return null;
    }

    private static function parseDate(?string $value): ?Carbon
    {
        if (! $value || $value === '-') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Admin responses and customer replies as one list, oldest first. */
    private static function conversation(ProductReport $report): array
    {
        $feedback = is_array($report->admin_feedback) ? $report->admin_feedback : [];
        $adminItems = ! empty($feedback['history']) && is_array($feedback['history'])
            ? $feedback['history']
            : (! empty($feedback['message']) ? [$feedback] : []);

        $rows = [];
        foreach ($adminItems as $i => $a) {
            $rows[] = [
                'id' => (string) ($a['id'] ?? 'admin_' . $i),
                'role' => 'admin',
                'author' => 'Admin',
                'date' => $a['date'] ?? null,
                'message' => (string) ($a['message'] ?? ''),
                'attachments' => [],
            ];
        }
        foreach ((array) $report->customer_replies as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            $rows[] = [
                'id' => (string) ($r['id'] ?? 'reply_' . $i),
                'role' => 'customer',
                'author' => 'You',
                'date' => $r['date'] ?? null,
                'message' => (string) ($r['message'] ?? ''),
                'attachments' => array_values(array_map(fn ($f) => [
                    'name' => $f['name'] ?? 'File',
                    'url' => asset(ltrim((string) ($f['path'] ?? ''), '/')),
                ], array_filter((array) ($r['attachments'] ?? []), 'is_array'))),
            ];
        }

        usort($rows, fn ($a, $b) => (self::parseDate($a['date'])?->timestamp ?? 0) <=> (self::parseDate($b['date'])?->timestamp ?? 0));

        return $rows;
    }

    /** Report Submitted → status changes → admin responses / customer replies, oldest first. */
    private static function timeline(ProductReport $report, array $conversation): array
    {
        $events = [[
            'type' => 'submitted',
            'title' => 'Report Submitted',
            'text' => 'Your report was submitted successfully.',
            'date' => optional($report->created_at)->format('M d, Y h:i A'),
        ]];

        foreach ((array) $report->status_history as $h) {
            $step = (string) ($h['step'] ?? '');
            if (! is_array($h) || ($h['date'] ?? '-') === '-' || in_array($step, ['Reported', ProductReport::STATUS_PENDING], true)) {
                continue;
            }
            $events[] = match ($step) {
                ProductReport::STATUS_UNDER_REVIEW => ['type' => 'review', 'title' => 'Under Review', 'text' => 'The report is being reviewed by our team.', 'date' => $h['date']],
                ProductReport::STATUS_RESOLVED => ['type' => 'resolved', 'title' => 'Resolved', 'text' => 'The report has been resolved and closed.', 'date' => $h['date']],
                ProductReport::STATUS_DISMISSED => ['type' => 'dismissed', 'title' => 'Dismissed', 'text' => 'The report was reviewed and dismissed.', 'date' => $h['date']],
                default => ['type' => 'review', 'title' => $step, 'text' => (string) ($h['description'] ?? ''), 'date' => $h['date']],
            };
        }

        $adminSeen = false;
        foreach ($conversation as $row) {
            if ($row['role'] === 'admin') {
                $events[] = $adminSeen
                    ? ['type' => 'admin', 'title' => 'Admin Update', 'text' => \Illuminate\Support\Str::limit($row['message'], 70), 'date' => $row['date']]
                    : ['type' => 'admin', 'title' => 'Response from Admin', 'text' => 'A response was provided regarding your report.', 'date' => $row['date']];
                $adminSeen = true;
            } else {
                $events[] = ['type' => 'customer', 'title' => 'Customer Reply', 'text' => 'You replied to the admin response.', 'date' => $row['date']];
            }
        }

        usort($events, function ($a, $b) {
            // The submission always opens the timeline and final states always close it.
            if (($a['type'] === 'submitted') !== ($b['type'] === 'submitted')) {
                return $a['type'] === 'submitted' ? -1 : 1;
            }
            $finalA = in_array($a['type'], ['resolved', 'dismissed'], true);
            $finalB = in_array($b['type'], ['resolved', 'dismissed'], true);
            if ($finalA !== $finalB) {
                return $finalA <=> $finalB;
            }
            return (self::parseDate($a['date'])?->timestamp ?? 0) <=> (self::parseDate($b['date'])?->timestamp ?? 0);
        });

        return $events;
    }

    public function index(Request $request)
    {
        $allReports = $this->ownedReports($request)->with('product')->orderBy('created_at', 'desc')->get();

        $transformed = $allReports->map(fn (ProductReport $report) => $this->present($report))->values();

        $stats = ProductReportController::statsFor($allReports);

        return response()->json([
            'success' => true,
            'stats' => $stats,
            'data' => $transformed,
        ]);
    }

    public function show(Request $request, $id)
    {
        $report = $this->findOwnedReport($request, $id);

        return response()->json([
            'success' => true,
            'data' => $this->present($report),
        ]);
    }

    public function reply(Request $request, $id)
    {
        $request->validate([
            'message' => 'required|string|max:2000',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|max:10240|mimes:jpg,jpeg,png,webp,pdf',
        ]);

        $report = $this->findOwnedReport($request, $id);

        if ($report->status === ProductReport::STATUS_DISMISSED) {
            return response()->json([
                'success' => false,
                'message' => 'This report was dismissed, so replies are closed. Please open a support ticket if you need more help.',
            ], 422);
        }

        $attachments = [];
        foreach ((array) $request->file('attachments', []) as $file) {
            if ($file && $file->isValid()) {
                $attachments[] = [
                    'name' => $file->getClientOriginalName(),
                    'path' => '/storage/' . $file->store('reported-products/replies', 'public'),
                ];
            }
        }

        $replies = $report->customer_replies ?? [];
        $userName = $request->user()->name ?: ($report->customer_name ?? 'Customer');

        $newReply = [
            'id' => 'reply_' . uniqid(),
            'author' => 'Customer',
            'user_name' => $userName,
            'date' => now()->format('M d, Y h:i A'),
            'message' => $request->input('message'),
            'attachments' => $attachments,
        ];

        $replies[] = $newReply;
        $report->customer_replies = $replies;
        $report->save();

        return response()->json([
            'success' => true,
            'message' => 'Reply sent successfully',
            'data' => $this->present($report),
        ]);
    }
}
