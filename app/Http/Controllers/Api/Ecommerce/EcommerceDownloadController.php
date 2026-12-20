<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderProof;
use App\Models\EcommerceTicket;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class EcommerceDownloadController extends Controller
{
    public function index(Request $request)
    {
        $entries = $this->entries($request);
        $filtered = $this->applyFilters($entries, $request);
        $sorted = $this->applySort($filtered, (string) $request->query('sort', 'newest'));

        $perPage = min(max((int) $request->query('per_page', 12), 1), 50);
        $page = max((int) $request->query('page', 1), 1);
        $total = $sorted->count();

        $items = $sorted->slice(($page - 1) * $perPage, $perPage)->values();
        $paginator = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return response()->json([
            'success' => true,
            'data' => $paginator,
            'summary' => $this->summary($sorted),
            'permissions' => $this->permissions(),
        ]);
    }

    public function stats(Request $request)
    {
        $entries = $this->entries($request);
        $summary = $this->summary($entries);

        // "Upcoming File Expirations" box: the two files that expire soonest.
        $upcoming = $entries
            ->filter(fn (array $e) => ! empty($e['expires_at']) && $e['availability'] !== 'expired')
            ->sortBy(fn (array $e) => \Carbon\Carbon::parse($e['expires_at'])->getTimestamp())
            ->take(2)
            ->values();

        return response()->json([
            'success' => true,
            'data' => $summary + [
                'upcoming_expirations' => $upcoming,
                'permissions' => $this->permissions(),
            ],
        ]);
    }

    public function show(Request $request, string $downloadId)
    {
        $entry = $this->findEntry($request, $downloadId);

        return response()->json([
            'success' => true,
            'data' => $entry,
        ]);
    }

    public function preview(Request $request, string $downloadId): StreamedResponse|\Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
    {
        $entry = $this->findEntry($request, $downloadId);
        if (! $this->downloadSettings()['allow_preview']) {
            // Printing streams the file too, so it stays available when printing is allowed.
            if (! ($request->query('purpose') === 'print' && $this->downloadSettings()['allow_print'])) {
                return response()->json(['success' => false, 'message' => 'File preview is disabled.'], 403);
            }
        }
        if (($entry['availability'] ?? 'available') === 'expired') {
            return response()->json(['success' => false, 'message' => 'This file has expired.'], 403);
        }
        $resolved = $this->resolveSource($entry);

        if (! $resolved) {
            return response()->json([
                'success' => false,
                'message' => 'Preview is not available for this file.',
            ], 422);
        }

        $disposition = in_array($resolved['mime'], ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)
            ? 'inline'
            : 'attachment';

        // A locked deliverable may be looked at, never saved: no preview when the browser would download it.
        if (($entry['can_preview'] ?? true) === false || (($entry['availability'] ?? '') === 'locked' && $disposition === 'attachment')) {
            return response()->json(['success' => false, 'message' => $entry['locked_reason'] ?? 'Preview is not available for this file.'], 403);
        }

        return $this->streamResolvedFile($resolved, $disposition);
    }

    public function download(Request $request, string $downloadId): StreamedResponse|\Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
    {
        $entry = $this->findEntry($request, $downloadId);
        $resolved = $this->resolveSource($entry);

        if (! $resolved) {
            return response()->json([
                'success' => false,
                'message' => 'Download is not available for this file.',
            ], 422);
        }

        if (($entry['availability'] ?? 'available') !== 'available') {
            return response()->json([
                'success' => false,
                'message' => match ($entry['availability'] ?? '') {
                    'expired' => 'This file has expired and can no longer be downloaded.',
                    'locked' => $entry['locked_reason'] ?? 'This file cannot be downloaded yet.',
                    default => 'You have reached the download limit for this file.',
                },
            ], 403);
        }

        $this->recordActivity($request, $downloadId, 'download');
        $this->logDownload($request, $downloadId, $entry);
        if (($entry['remaining_downloads'] ?? null) === 1) {
            $this->notifyLimitReached($request, $entry);
        }

        // Increment download count if customer file
        if (($entry['source_type'] ?? '') === 'customer_file' && ! empty($entry['source_id'])) {
            try {
                \App\Models\EcommerceCustomerFile::where('id', $entry['source_id'])->increment('download_count');
            } catch (\Throwable) {}
        }

        return $this->streamResolvedFile($resolved, 'attachment');
    }

    /** Records that the signed-in user opened the File Preview popup. */
    public function markViewed(Request $request, string $downloadId)
    {
        $this->findEntry($request, $downloadId);
        if (! $this->downloadSettings()['allow_preview']) {
            return response()->json(['success' => false, 'message' => 'File preview is disabled.'], 403);
        }
        $this->recordActivity($request, $downloadId, 'view');

        return response()->json([
            'success' => true,
            'data' => $this->findEntry($request, $downloadId),
        ]);
    }

    /** Records that the signed-in user printed the file. */
    public function markPrinted(Request $request, string $downloadId)
    {
        $entry = $this->findEntry($request, $downloadId);
        if (! $this->downloadSettings()['allow_print']) {
            return response()->json(['success' => false, 'message' => 'File printing is disabled.'], 403);
        }
        if (($entry['availability'] ?? 'available') === 'expired') {
            return response()->json([
                'success' => false,
                'message' => 'This file has expired and can no longer be printed.',
            ], 403);
        }
        $this->recordActivity($request, $downloadId, 'print');

        return response()->json(['success' => true]);
    }

    public function bulkDownload(Request $request): StreamedResponse|\Illuminate\Http\JsonResponse
    {
        $entries = $this->applySort($this->applyFilters($this->entries($request), $request), (string) $request->query('sort', 'newest'));
        $items = $entries->filter(fn ($e) => ($e['availability'] ?? 'available') === 'available')->values();

        if ($items->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No downloadable files were found for the selected filters.',
            ], 422);
        }

        $zipName = 'mecarvi-downloads-' . now()->format('Y-m-d-His') . '.zip';
        $zipPath = storage_path('app/tmp/' . $zipName);
        if (! is_dir(dirname($zipPath))) {
            mkdir(dirname($zipPath), 0777, true);
        }

        if (! class_exists(ZipArchive::class)) {
            return response()->json([
                'success' => false,
                'message' => 'ZIP downloads are not available on this server.',
            ], 500);
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return response()->json([
                'success' => false,
                'message' => 'Could not prepare the download archive.',
            ], 500);
        }

        $manifest = [];

        foreach ($items as $index => $entry) {
            $resolved = $this->resolveSource($entry);
            $entryName = $this->safeFileName(($index + 1) . '-' . ($entry['title'] ?? 'download'));

            if ($resolved && $resolved['type'] === 'storage' && Storage::disk($resolved['disk'])->exists($resolved['path'])) {
                $zip->addFile(Storage::disk($resolved['disk'])->path($resolved['path']), $entryName . '.' . $resolved['extension']);
                continue;
            }

            if ($resolved && $resolved['type'] === 'remote') {
                try {
                    $response = Http::timeout(60)->get($resolved['url']);
                    if ($response->successful()) {
                        $zip->addFromString($entryName . '.' . $resolved['extension'], $response->body());
                        continue;
                    }
                } catch (\Throwable) {
                    // Fall through to manifest entry.
                }
            }

            $manifest[] = $entryName . ' | ' . ($entry['download_source'] ?? 'unavailable');
        }

        if ($manifest) {
            $zip->addFromString('_MANIFEST.txt', implode(PHP_EOL, $manifest));
        }

        $zip->close();

        return response()->streamDownload(function () use ($zipPath) {
            readfile($zipPath);
            @unlink($zipPath);
        }, $zipName, [
            'Content-Type' => 'application/zip',
        ]);
    }

    public function requestFiles(Request $request)
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
            'category' => ['nullable', 'string', 'max:255'],
            'download_ids' => ['nullable', 'array'],
            'download_ids.*' => ['string', 'max:255'],
        ]);

        $user = $request->user();
        $ticket = EcommerceTicket::create([
            'ticket_number' => 'TKT-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(4)),
            'user_id' => $user->id,
            'customer_name' => $user->name,
            'contact_email' => $user->email,
            'subject' => $validated['subject'],
            'category' => $validated['category'] ?? 'Downloads',
            'priority' => 'normal',
            'status' => 'open',
            'message' => $validated['message'],
            'source_page' => 'downloads',
            'metadata' => [
                'download_ids' => $validated['download_ids'] ?? [],
            ],
            'last_customer_reply_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Your file request has been submitted.',
            'data' => $ticket,
        ], 201);
    }

    private function resolveUser(Request $request)
    {
        $user = $request->user();
        if ($user) {
            return $user;
        }

        $token = $request->bearerToken() ?: $request->query('token') ?: $request->query('auth_token') ?: $request->header('X-Central-Auth-Token');
        if ($token && class_exists(\Laravel\Sanctum\PersonalAccessToken::class)) {
            try {
                $accessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
                if ($accessToken && $accessToken->tokenable) {
                    return $accessToken->tokenable;
                }
            } catch (\Throwable) {}
        }

        return null;
    }

    private function entries(Request $request)
    {
        $user = $this->resolveUser($request);
        
        $ordersQuery = EcommerceOrder::query()
            ->with(['items.product.category', 'proofs']);

        if ($user && ! (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())) {
            if (Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
                $ordersQuery->where('user_id', $user->id);
            }
        }

        $orders = $ordersQuery->latest()->get();
        $entries = collect();

        foreach ($orders as $order) {
            foreach ($order->proofs as $proof) {
                // Draft proofs are the team's work in progress: the customer never sees them.
                if (in_array(strtolower((string) $proof->status), ['draft', 'pending'], true)) {
                    continue;
                }
                if ($proof->file_url) {
                    $entries->push($this->proofEntry($order, $proof));
                }
                foreach ((array) (($proof->details ?? [])['deliverables'] ?? []) as $deliverable) {
                    if (is_array($deliverable) && ! empty($deliverable['path'])) {
                        $entries->push($this->deliverableEntry($order, $proof, $deliverable));
                    }
                }
            }

            foreach ($order->items as $item) {
                $product = $item->product;

                if ($product && ($product->is_digital || ! empty($product->download_url))) {
                    $entries->push($this->digitalProductEntry($order, $item));
                }

                foreach ($this->customizationFiles($item) as $fileIndex => $file) {
                    $entries->push($this->customizationFileEntry($order, $item, $file, $fileIndex));
                }
            }
        }

        $customerFilesQuery = \App\Models\EcommerceCustomerFile::query();

        if ($user && ! (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())) {
            $userEmail = strtolower(trim((string) $user->email));
            $customerFilesQuery->where(function ($q) use ($user, $userEmail) {
                $q->where('user_id', $user->id);
                if ($userEmail !== '') {
                    $q->orWhereHas('user', function ($uq) use ($userEmail) {
                        $uq->whereRaw('LOWER(email) = ?', [$userEmail]);
                    });
                }
            });
        }

        $customerFiles = $customerFilesQuery
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Inactive', 'Deactivated']))
            ->latest()->get();

        foreach ($customerFiles as $cf) {
            $entries->push($this->customerFileEntry($cf));
        }

        $entries = $entries->filter(fn ($entry) => ! empty($entry['download_source']))->values();

        $entries = $this->withAccess($entries, $user);

        if ($this->downloadSettings()['auto_remove_expired']) {
            $entries = $entries->reject(fn ($e) => $e['availability'] === 'expired')->values();
        }

        return $entries;
    }

    /**
     * Adds per-user activity (viewed / downloaded / printed), the download
     * limit, the expiry date and the resulting availability to every entry.
     * Per-file values on customer files win; otherwise the admin Downloads
     * settings (max_downloads_limit, download_expiry in days) apply.
     */
    private function withAccess($entries, $user)
    {
        $settings = $this->downloadSettings();
        $defaultLimit = (int) $settings['max_downloads_limit'];
        $defaultExpiryDays = (int) $settings['download_expiry'];

        $activity = collect();
        if ($user && Schema::hasTable('ecommerce_download_activities')) {
            $activity = \App\Models\EcommerceDownloadActivity::query()
                ->where('user_id', $user->id)
                ->whereIn('download_id', $entries->pluck('id')->all())
                ->get()
                ->keyBy('download_id');
        }

        $now = now();

        return $entries->map(function (array $entry) use ($activity, $defaultLimit, $defaultExpiryDays, $now) {
            $row = $activity->get($entry['id']);
            $downloads = (int) ($row->download_count ?? 0);
            $views = (int) ($row->view_count ?? 0);
            $prints = (int) ($row->print_count ?? 0);

            $limit = $entry['download_limit'] ?? null;
            $limit = $limit !== null ? (int) $limit : ($defaultLimit > 0 ? $defaultLimit : null);

            $uploadedAt = ! empty($entry['created_at']) ? \Carbon\Carbon::parse($entry['created_at']) : null;
            $expiresAt = ! empty($entry['expires_at'])
                ? \Carbon\Carbon::parse($entry['expires_at'])
                : ($uploadedAt && $defaultExpiryDays > 0 ? $uploadedAt->copy()->addDays($defaultExpiryDays) : null);

            $remaining = $limit !== null ? max(0, $limit - $downloads) : null;
            $expired = $expiresAt !== null && $expiresAt->lte($now);
            $availability = $expired ? 'expired' : ($remaining === 0 ? 'limit_reached' : 'available');
            // Proof deliverables follow their Download Permission (after approval / payment, preview only).
            if ($availability === 'available' && ($entry['can_download'] ?? true) === false) {
                $availability = 'locked';
            }

            return array_merge($entry, [
                'description' => $entry['description'] ?? null,
                'view_count' => $views,
                'user_download_count' => $downloads,
                'print_count' => $prints,
                'is_viewed' => $views > 0,
                'is_downloaded' => $downloads > 0,
                'download_limit' => $limit,
                'remaining_downloads' => $remaining,
                'expires_at' => $expiresAt?->toIso8601String(),
                'upload_label' => $uploadedAt ? $uploadedAt->format('M j, Y – g:i A') : null,
                'expiry_label' => $expiresAt ? $expiresAt->format('M j, Y – g:i A') : null,
                'nearing_expiry' => ! $expired && $expiresAt !== null && $expiresAt->lte($now->copy()->addDays(7)),
                'availability' => $availability,
                'availability_label' => match ($availability) {
                    'expired' => 'Expired',
                    'locked' => ($entry['permission'] ?? '') === 'preview_only' ? 'Preview Only' : 'Locked',
                    'limit_reached' => 'Limit Reached',
                    default => 'Available',
                },
            ]);
        })->values();
    }

    private function recordActivity(Request $request, string $downloadId, string $kind): void
    {
        $user = $this->resolveUser($request);
        if (! $user || ! Schema::hasTable('ecommerce_download_activities')) {
            return;
        }

        $row = \App\Models\EcommerceDownloadActivity::firstOrCreate(
            ['user_id' => $user->id, 'download_id' => $downloadId],
            ['view_count' => 0, 'download_count' => 0, 'print_count' => 0]
        );

        $column = ['view' => 'view_count', 'download' => 'download_count', 'print' => 'print_count'][$kind];
        $stamp = ['view' => 'last_viewed_at', 'download' => 'last_downloaded_at', 'print' => 'last_printed_at'][$kind];
        $row->increment($column, 1, [$stamp => now()]);
    }

    private function downloadSettings(): array
    {
        return \App\Services\DownloadSettingsService::get();
    }

    /** Settings the panel page needs to show / hide actions. */
    private function permissions(): array
    {
        $s = $this->downloadSettings();

        return [
            'allow_preview' => $s['allow_preview'],
            'allow_print' => $s['allow_print'],
        ];
    }

    private function logDownload(Request $request, string $downloadId, array $entry): void
    {
        if (! $this->downloadSettings()['enable_download_logs'] || ! Schema::hasTable('ecommerce_download_logs')) {
            return;
        }

        try {
            $ua = (string) $request->userAgent();
            $parsed = \App\Services\LoginHistoryRecorder::parseUserAgent($ua);
            \App\Models\EcommerceDownloadLog::create([
                'user_id' => $this->resolveUser($request)?->id,
                'download_id' => $downloadId,
                'customer_file_id' => ($entry['source_type'] ?? '') === 'customer_file' ? (int) $entry['source_id'] : null,
                'ip_address' => $request->ip(),
                'location' => $this->requestLocation($request),
                'device_type' => $parsed['device_type'],
                'os' => $parsed['os'],
                'browser' => trim($parsed['browser'] . ' ' . ltrim($parsed['browser_version'], 'v')),
                'user_agent' => mb_substr($ua, 0, 1000),
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * Location from the edge proxy's geo headers when present (Cloudflare /
     * load balancer). No third-party lookup is made with customer IPs.
     */
    private function requestLocation(Request $request): ?string
    {
        $city = $request->header('CF-IPCity') ?: $request->header('X-Geo-City');
        $region = $request->header('CF-Region-Code') ?: $request->header('X-Geo-Region');
        $country = $request->header('CF-IPCountry') ?: $request->header('X-Geo-Country');
        $parts = array_values(array_filter([$city, $region, $country]));
        if ($parts) {
            return implode(', ', $parts);
        }

        $ip = (string) $request->ip();
        if ($ip !== '' && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return 'Local network';
        }

        return null;
    }

    private function notifyLimitReached(Request $request, array $entry): void
    {
        $user = $this->resolveUser($request);
        if (! $user || ! $this->downloadSettings()['notify_limit_reached']) {
            return;
        }
        try {
            \App\Models\UserNotification::firstOrCreate(
                ['user_id' => $user->id, 'dedupe_key' => 'download-limit-' . $entry['id']],
                [
                    'category' => 'downloads',
                    'type' => 'download_limit_reached',
                    'title' => 'Download limit reached',
                    'body' => 'You have used all downloads for "' . ($entry['title'] ?? 'your file') . '". Contact support if you need more.',
                    'link' => '/downloads',
                    'data' => ['download_id' => $entry['id']],
                ]
            );
        } catch (\Throwable) {
        }
    }

    private function customerFileEntry(\App\Models\EcommerceCustomerFile $file): array
    {
        $path = (string) $file->file_path;
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: $file->file_type ?: 'file');

        return $this->makeEntry([
            'id' => 'customerfile-' . $file->id,
            'source_type' => 'customer_file',
            'source_id' => (string) $file->id,
            'order_id' => null,
            'order_number' => null,
            'title' => $file->file_name,
            'category' => $file->category,
            'format' => strtoupper($ext),
            'status' => 'Ready',
            'status_key' => 'ready',
            'created_at' => optional($file->created_at)->toIso8601String(),
            'download_source' => $path,
            'download_name' => $this->safeFileName($file->file_name ?: 'download') . '.' . $ext,
            'source_label' => 'Customer file',
            'description' => $file->description,
            'download_limit' => $file->download_limit ?? null,
            'expires_at' => $file->expires_at?->toIso8601String(),
        ]);
    }

    private function proofEntry(EcommerceOrder $order, EcommerceOrderProof $proof): array
    {
        $path = (string) $proof->file_path;
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'pdf');

        return $this->makeEntry([
            'id' => 'proof-' . $proof->id,
            'source_type' => 'proof',
            'source_id' => (string) $proof->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'title' => $proof->proof_type,
            'category' => 'Order Proof',
            'format' => strtoupper($ext),
            'status' => $this->mapProofStatus($proof->status),
            'status_key' => $proof->status,
            'created_at' => optional($proof->created_at)->toIso8601String(),
            'download_source' => $path,
            'download_name' => $this->safeFileName($proof->proof_type ?: 'proof') . '.' . $ext,
            'source_label' => 'Proof file',
            'description' => 'Proof file for order #' . $order->order_number . '.',
        ]);
    }

    /** One File Deliverable of a proof (Add Order Proof popup), with its download permission. */
    private function deliverableEntry(EcommerceOrder $order, EcommerceOrderProof $proof, array $d): array
    {
        $proof->setRelation('order', $order);
        $access = \App\Services\OrderProofBuilderService::deliverableAccess($proof, $d);
        $path = (string) $d['path'];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'file');

        return $this->makeEntry([
            'id' => 'proofdeliv-' . $proof->id . '-' . ($d['id'] ?? md5($path)),
            'source_type' => 'proof_deliverable',
            'source_id' => (string) $proof->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'title' => $d['display_name'] ?? ($d['name'] ?? 'Proof file'),
            'category' => $d['category'] ?? 'Order Proof',
            'format' => strtoupper($ext),
            'status' => $this->mapProofStatus($proof->status),
            'status_key' => $proof->status,
            'created_at' => optional($proof->created_at)->toIso8601String(),
            'download_source' => $path,
            'download_name' => $d['name'] ?? basename($path),
            'source_label' => 'Proof ' . ($proof->reference_code ?: '#' . $proof->id),
            'description' => ($d['description'] ?? null) ?: 'Proof file for order #' . $order->order_number . '.',
            'permission' => $d['permission'] ?? 'immediate',
            'can_download' => $access['can_download'],
            'can_preview' => $access['can_preview'],
            'locked_reason' => $access['reason'],
        ]);
    }

    private function digitalProductEntry(EcommerceOrder $order, $item): array
    {
        $product = $item->product;
        $image = Arr::wrap($product?->images ?? []);
        $download = (string) ($product->download_url ?? '');
        $ext = strtolower(pathinfo(parse_url($download, PHP_URL_PATH) ?? $download, PATHINFO_EXTENSION) ?: 'zip');

        return $this->makeEntry([
            'id' => 'digital-' . $item->id,
            'source_type' => 'digital_product',
            'source_id' => (string) $item->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'title' => $product->name ?? $item->product_name,
            'category' => $product?->category?->name ?? 'Digital Product',
            'format' => strtoupper($ext),
            'status' => 'Ready',
            'status_key' => 'ready',
            'created_at' => optional($order->created_at)->toIso8601String(),
            'download_source' => $download,
            'download_name' => $this->safeFileName($product->name ?? $item->product_name ?? 'download') . '.' . $ext,
            'thumbnail' => $image[0] ?? null,
            'source_label' => 'Digital product',
            'description' => $product?->short_description ?: strip_tags((string) ($product?->description ?? '')) ?: null,
        ]);
    }

    private function customizationFileEntry(EcommerceOrder $order, $item, array $file, int $index): array
    {
        $path = (string) ($file['path'] ?? $file['file_path'] ?? '');
        $name = (string) ($file['original_name'] ?? basename($path) ?: 'file');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: pathinfo($path, PATHINFO_EXTENSION) ?: 'bin');
        $baseName = pathinfo($name, PATHINFO_FILENAME) ?: $name;

        return $this->makeEntry([
            'id' => 'file-' . $order->id . '-' . $item->id . '-' . $index,
            'source_type' => 'customization_file',
            'source_id' => (string) $item->id . '-' . $index,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'title' => $name,
            'category' => ucfirst((string) ($file['file_type'] ?? 'Artwork Uploads')),
            'format' => strtoupper($ext),
            'status' => 'Ready',
            'status_key' => 'ready',
            'created_at' => optional($order->created_at)->toIso8601String(),
            'download_source' => $path,
            'download_name' => $this->safeFileName($baseName) . '.' . $ext,
            'source_label' => 'Customization file',
            'description' => 'Artwork uploaded with order #' . $order->order_number . '.',
        ]);
    }

    private function makeEntry(array $payload): array
    {
        $resolved = $this->resolveSource($payload);
        $size = $resolved['size'] ?? null;
        
        $thumbnail = $payload['thumbnail'] ?? null;
        if (! $thumbnail && $resolved) {
            $ext = strtolower($resolved['extension'] ?? '');
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                if ($resolved['type'] === 'storage') {
                    $thumbnail = Storage::disk($resolved['disk'])->url($resolved['path']);
                } elseif ($resolved['type'] === 'remote') {
                    $thumbnail = $resolved['url'];
                }
            } elseif ($ext === 'pdf') {
                $title = strtolower($payload['title'] ?? '');
                if (str_contains($title, 'digitized') || str_contains($title, 'design') || str_contains($title, 'stitch')) {
                    $thumbnail = url('/mock-assets/digitization_mockup.png');
                } else {
                    $thumbnail = url('/mock-assets/apparel_mockup.png');
                }
            }
        }

        return array_merge($payload, [
            'size_bytes' => $size,
            'size' => $this->humanSize($size),
            'date' => $payload['created_at'] ? optional(\Carbon\Carbon::parse($payload['created_at']))->format('M j, Y') : now()->format('M j, Y'),
            'download_url' => $this->downloadUrl($payload['id']),
            'preview_url' => $this->previewUrl($payload['id']),
            'thumbnail_url' => $thumbnail,
            'order_label' => 'Order #' . ($payload['order_number'] ?? ''),
        ]);
    }

    private function resolveSource(array $entry): ?array
    {
        $source = (string) ($entry['download_source'] ?? '');
        if ($source === '') {
            return null;
        }

        if (Str::startsWith($source, ['http://', 'https://'])) {
            $name = $entry['download_name'] ?? basename(parse_url($source, PHP_URL_PATH) ?: 'download');

            return [
                'type' => 'remote',
                'url' => $source,
                'name' => $name,
                'mime' => $entry['mime'] ?? 'application/octet-stream',
                'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: 'bin'),
            ];
        }

        if (Str::startsWith($source, ['/assets/', '/mock-assets/', '/storage/'])) {
            if (Str::startsWith($source, '/storage/')) {
                $relative = ltrim(Str::after($source, '/storage/'), '/');
                $disk = 'public';
                $path = $relative;
                $name = $entry['download_name'] ?? basename($path);
                $mime = Storage::disk($disk)->exists($path)
                    ? Storage::disk($disk)->mimeType($path)
                    : 'application/octet-stream';

                return [
                    'type' => 'storage',
                    'disk' => $disk,
                    'path' => $path,
                    'name' => $name,
                    'mime' => $mime,
                    'size' => Storage::disk($disk)->exists($path) ? Storage::disk($disk)->size($path) : null,
                    'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: 'bin'),
                ];
            }

            return [
                'type' => 'remote',
                'url' => url($source),
                'name' => $entry['download_name'] ?? basename($source),
                'mime' => $entry['mime'] ?? 'application/octet-stream',
                'extension' => strtolower(pathinfo($entry['download_name'] ?? basename($source), PATHINFO_EXTENSION) ?: 'bin'),
            ];
        }

        if (Storage::disk('public')->exists($source)) {
            $name = $entry['download_name'] ?? basename($source);
            return [
                'type' => 'storage',
                'disk' => 'public',
                'path' => $source,
                'name' => $name,
                'mime' => Storage::disk('public')->mimeType($source),
                'size' => Storage::disk('public')->size($source),
                'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: 'bin'),
            ];
        }

        return null;
    }

    private function findEntry(Request $request, string $downloadId): array
    {
        $entry = $this->entries($request)->firstWhere('id', $downloadId);

        if (! $entry) {
            // Direct lookup fallback — only for files the signed-in user owns
            // (or a super admin), and never for deactivated files.
            $user = $this->resolveUser($request);
            $isAdmin = $user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin();
            $owns = fn ($ownerId) => $user && ($isAdmin || (int) $ownerId === (int) $user->id);

            if (Str::startsWith($downloadId, 'customerfile-') || is_numeric($downloadId)) {
                $cfId = (int) (is_numeric($downloadId) ? $downloadId : Str::after($downloadId, 'customerfile-'));
                $cf = \App\Models\EcommerceCustomerFile::find($cfId);
                if ($cf && $owns($cf->user_id) && ! in_array($cf->status, ['Inactive', 'Deactivated'], true)) {
                    $entry = $this->customerFileEntry($cf);
                }
            } elseif (Str::startsWith($downloadId, 'proof-')) {
                $proofId = (int) Str::after($downloadId, 'proof-');
                $proof = EcommerceOrderProof::with('order')->find($proofId);
                if ($proof && $proof->order && $owns($proof->order->user_id)) {
                    $entry = $this->proofEntry($proof->order, $proof);
                }
            } elseif (Str::startsWith($downloadId, 'proofdeliv-')) {
                $proofId = (int) Str::between($downloadId, 'proofdeliv-', '-');
                $proof = EcommerceOrderProof::with('order')->find($proofId);
                if ($proof && $proof->order && $owns($proof->order->user_id) && ! in_array($proof->status, ['draft', 'pending'], true)) {
                    foreach ((array) (($proof->details ?? [])['deliverables'] ?? []) as $d) {
                        if (is_array($d) && ! empty($d['path']) && $downloadId === 'proofdeliv-' . $proof->id . '-' . ($d['id'] ?? md5($d['path']))) {
                            $entry = $this->deliverableEntry($proof->order, $proof, $d);
                        }
                    }
                }
            } elseif (Str::startsWith($downloadId, 'digital-')) {
                $itemId = (int) Str::after($downloadId, 'digital-');
                $item = \App\Models\EcommerceOrderItem::with(['order', 'product'])->find($itemId);
                if ($item && $item->order && $owns($item->order->user_id)) {
                    $entry = $this->digitalProductEntry($item->order, $item);
                }
            }
        }

        abort_if(! $entry, 404, 'Download not found.');

        if (! array_key_exists('availability', $entry)) {
            $entry = $this->withAccess(collect([$entry]), $this->resolveUser($request))->first();
        }

        abort_if($entry['availability'] === 'expired' && $this->downloadSettings()['auto_remove_expired'], 404, 'Download not found.');

        return $entry;
    }

    private function applyFilters($entries, Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $source = strtolower(trim((string) $request->query('source', 'all')));
        $status = strtolower(trim((string) $request->query('status', 'all')));
        $type = strtoupper(trim((string) $request->query('type', 'all')));

        return $entries->filter(function (array $entry) use ($search, $source, $status, $type) {
            if ($type !== '' && $type !== 'ALL' && self::formatBucket((string) ($entry['format'] ?? '')) !== $type) {
                return false;
            }

            if ($search !== '') {
                $haystack = strtolower(implode(' ', Arr::only($entry, ['title', 'category', 'order_number', 'status', 'source_label'])));
                if (! str_contains($haystack, strtolower($search))) {
                    return false;
                }
            }

            if ($source !== 'all' && ! str_contains((string) $entry['source_type'], $source)) {
                return false;
            }

            if ($status !== 'all' && strtolower((string) $entry['status_key']) !== $status && strtolower((string) $entry['status']) !== $status) {
                return false;
            }

            return true;
        })->values();
    }

    private function applySort($entries, string $sort)
    {
        return match ($sort) {
            'oldest' => $entries->sortBy(fn (array $entry) => $entry['created_at'] ?? '')->values(),
            'title' => $entries->sortBy(fn (array $entry) => strtolower((string) $entry['title']))->values(),
            default => $entries->sortByDesc(fn (array $entry) => $entry['created_at'] ?? '')->values(),
        };
    }

    private function streamResolvedFile(array $resolved, string $disposition): StreamedResponse|\Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
    {
        if ($resolved['type'] === 'storage') {
            $disk = $resolved['disk'] ?? 'public';
            $path = $resolved['path'];

            if (Storage::disk($disk)->exists($path)) {
                $fullPath = Storage::disk($disk)->path($path);
                $headers = [
                    'Content-Type' => $resolved['mime'] ?? 'application/octet-stream',
                    'Access-Control-Expose-Headers' => 'Content-Disposition, Content-Length',
                ];

                if ($disposition === 'attachment') {
                    return response()->download($fullPath, $resolved['name'], $headers);
                }

                return response()->file($fullPath, $headers);
            }
        }

        if ($resolved['type'] === 'remote') {
            try {
                $response = Http::timeout(60)->get($resolved['url']);
            } catch (\Throwable) {
                return response()->json([
                    'success' => false,
                    'message' => 'The file could not be retrieved right now.',
                ], 422);
            }

            if (! $response->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'The file could not be retrieved right now.',
                ], 422);
            }

            $mime = (string) $response->header('Content-Type', $resolved['mime'] ?? 'application/octet-stream');

            return response()->stream(function () use ($response) {
                echo $response->body();
            }, 200, [
                'Content-Type' => $mime,
                'Content-Disposition' => $disposition . '; filename="' . $resolved['name'] . '"',
                'Access-Control-Expose-Headers' => 'Content-Disposition, Content-Length',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Download is not available for this file.',
        ], 422);
    }

    private function summary($entries): array
    {
        $bytes = (int) $entries->sum(fn (array $entry) => (int) ($entry['size_bytes'] ?? 0));
        $verifiedCount = (int) $entries->where('status', 'Ready')->count();
        $total = max(1, $entries->count());

        // Buckets shown on the page: PDF, PSD, AI, PNG, ZIP, DST, PES, Other.
        $buckets = ['PDF', 'PSD', 'AI', 'PNG', 'ZIP', 'DST', 'PES', 'OTHER'];
        $typeCounts = array_fill_keys($buckets, 0);
        $typeBytes = array_fill_keys($buckets, 0);
        foreach ($entries as $e) {
            $fmt = self::formatBucket((string) ($e['format'] ?? ''));
            $typeCounts[$fmt]++;
            $typeBytes[$fmt] += (int) ($e['size_bytes'] ?? 0);
        }

        $storageLimit = 50 * 1024 * 1024 * 1024; // 50 GB
        $usedPercentage = round(($bytes / $storageLimit) * 100, 2);
        $downloaded = (int) $entries->where('is_downloaded', true)->count();

        return [
            'available_files' => $entries->count(),
            'storage_used_bytes' => $bytes,
            'storage_used' => $this->humanSize($bytes) === '-' ? '0 B' : $this->humanSize($bytes),
            'storage_limit' => '50 GB',
            'storage_limit_bytes' => $storageLimit,
            'storage_used_percentage' => $usedPercentage,
            'downloaded_files' => $downloaded,
            'not_downloaded_files' => $entries->count() - $downloaded,
            'viewed_files' => (int) $entries->where('is_viewed', true)->count(),
            'printed_files' => (int) $entries->filter(fn ($e) => ($e['print_count'] ?? 0) > 0)->count(),
            'nearing_expiration_files' => (int) $entries->where('nearing_expiry', true)->count(),
            'expired_files' => (int) $entries->where('availability', 'expired')->count(),
            'unviewed_files' => (int) $entries->where('is_viewed', false)->count(),
            'file_type_counts' => $typeCounts,
            'storage_by_type' => $typeBytes,
            'storage_by_type_label' => array_map(fn ($b) => $b > 0 ? $this->humanSize($b) : '0 MB', $typeBytes),
            'verified_assets' => (int) round(($verifiedCount / $total) * 100),
            'verified_assets_count' => $verifiedCount,
        ];
    }

    public static function formatBucket(string $format): string
    {
        $f = strtoupper(trim($format));
        return in_array($f, ['PDF', 'PSD', 'AI', 'PNG', 'ZIP', 'DST', 'PES'], true) ? $f : 'OTHER';
    }

    private function customizationFiles($item): array
    {
        $files = data_get($item->product_options, 'files', []);
        return is_array($files) ? $files : [];
    }

    private function mapProofStatus(string $status): string
    {
        return match (strtolower($status)) {
            'approved' => 'Ready',
            'rejected' => 'Needs Revision',
            default => 'Processing',
        };
    }

    private function previewUrl(string $downloadId): string
    {
        return route('api.v1.ecommerce.downloads.preview', ['downloadId' => $downloadId]);
    }

    private function downloadUrl(string $downloadId): string
    {
        return route('api.v1.ecommerce.downloads.download', ['downloadId' => $downloadId]);
    }

    private function safeFileName(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return 'download';
        }

        return Str::of($value)->replaceMatches('/[^\w\-\.]+/', '-')->trim('-')->lower()->toString() ?: 'download';
    }

    private function humanSize(?int $bytes): string
    {
        if (! $bytes || $bytes < 0) {
            return '-';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $i = 0;

        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return round($value, $i === 0 ? 0 : 1) . ' ' . $units[$i];
    }
}
