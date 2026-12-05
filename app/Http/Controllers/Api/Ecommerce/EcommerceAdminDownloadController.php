<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\EcommerceCustomerFile;
use App\Models\User;
use App\Models\SiteSetting;
use App\Models\EcommerceDownloadLog;
use App\Models\UserNotification;
use App\Services\DownloadSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class EcommerceAdminDownloadController extends Controller
{
    public function index(Request $request)
    {
        $query = EcommerceCustomerFile::with('user');

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->has('search') && $request->search != '') {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('file_name', 'like', "%{$search}%")
                  ->orWhere('category', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($u) use ($search) {
                      $u->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->has('category') && $request->category !== 'all') {
            $query->where('category', $request->category);
        }

        if ($request->has('file_type') && $request->file_type !== 'all') {
            $query->where('file_type', strtolower($request->file_type));
        }

        if ($request->has('recipient_type') && $request->recipient_type !== 'all') {
            $type = strtolower($request->recipient_type);
            $businessRoles = ['business', 'business_user', 'business-customer', 'company', 'seller'];
            if ($type === 'business') {
                $query->whereHas('user', function ($u) use ($businessRoles) {
                    $u->whereIn('role', $businessRoles)
                      ->orWhereHas('roles', fn($r) => $r->whereIn('name', $businessRoles));
                });
            } elseif ($type === 'customer') {
                $query->whereHas('user', function ($u) use ($businessRoles) {
                    $u->where('role', 'customer')
                      ->orWhere(function ($sub) use ($businessRoles) {
                          $sub->whereNotIn('role', $businessRoles)
                              ->whereDoesntHave('roles', fn($r) => $r->whereIn('name', $businessRoles));
                      });
                });
            }
        }

        $sort = $request->query('sort', 'newest');
        switch ($sort) {
            case 'oldest':
                $query->orderBy('created_at', 'asc');
                break;
            case 'downloads':
                $query->orderBy('download_count', 'desc');
                break;
            case 'size':
                $query->orderBy('size_bytes', 'desc');
                break;
            case 'newest':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $perPage = min(max((int) $request->query('per_page', 9), 1), 100);
        $files = $query->paginate($perPage);

        $businessRoles = ['business', 'business_user', 'business-customer', 'company', 'seller'];

        $settings = DownloadSettingsService::get();
        $files->getCollection()->transform(fn ($file) => $this->present($file, $settings, $businessRoles));

        return response()->json([
            'success' => true,
            'data' => $files,
        ]);
    }

    public function users(Request $request)
    {
        $search = $request->query('search', '');
        $businessRoles = ['business', 'business_user', 'business-customer', 'company', 'seller'];

        $query = User::query();
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%");
            });
        }

        $allUsers = $query->orderBy('name', 'asc')->limit(150)->get();

        $customers = [];
        $businesses = [];

        foreach ($allUsers as $user) {
            $isBiz = in_array($user->role, $businessRoles, true);
            $bizName = $user->business_name ?? $user->company_name ?? ($isBiz ? ($user->name ? $user->name . "'s Business" : "Business Account") : null);

            $payload = [
                'id' => $user->id,
                'name' => $user->name,
                'business_name' => $bizName,
                'email' => $user->email,
                'role' => $user->role ?? ($isBiz ? 'business' : 'customer'),
                'type' => $isBiz ? 'business' : 'customer',
                'avatar' => $user->avatar ?? '',
            ];

            if ($isBiz) {
                $businesses[] = $payload;
            } else {
                $customers[] = $payload;
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'customers' => $customers,
                'businesses' => $businesses,
                'all' => array_merge($customers, $businesses),
            ],
        ]);
    }

    public function stats()
    {
        $settings = DownloadSettingsService::get();
        $files = EcommerceCustomerFile::query()->get(['id', 'user_id', 'file_type', 'file_path', 'category', 'size_bytes', 'download_count', 'expires_at', 'created_at', 'status']);

        $storageUsed = (int) $files->sum('size_bytes');
        $storageLimit = 50 * 1024 * 1024 * 1024; // 50 GB
        $soon = now()->addDays(7);

        $nearExpiring = $files->filter(function ($f) use ($settings, $soon) {
            $exp = $this->effectiveExpiry($f, $settings);
            return $exp && $exp->isFuture() && $exp->lte($soon) && ! in_array($f->status, ['Inactive', 'Deactivated'], true);
        })->count();

        // Storage Overview donut: top 4 categories by size + Others
        $byCategory = $files->groupBy(fn ($f) => $f->category ?: 'General')
            ->map(fn ($g, $name) => ['name' => $name, 'size' => (int) $g->sum('size_bytes'), 'count' => $g->count()])
            ->sortByDesc('size')->values();
        $top = $byCategory->take(4)->values();
        $rest = $byCategory->slice(4);
        if ($rest->isNotEmpty()) {
            $top->push(['name' => 'Others', 'size' => (int) $rest->sum('size'), 'count' => (int) $rest->sum('count')]);
        }

        // File Format Breakdown
        $formats = array_fill_keys(['PDF', 'PSD', 'AI', 'PNG', 'ZIP', 'DST', 'PES', 'JPG', 'OTHER'], 0);
        foreach ($files as $f) {
            $formats[$this->formatKey($f)]++;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'total_files' => $files->count(),
                'total_customers' => $files->pluck('user_id')->unique()->count(),
                'total_users' => $files->pluck('user_id')->unique()->count(),
                'total_files_downloaded' => $files->where('download_count', '>', 0)->count(),
                'total_downloads' => (int) $files->sum('download_count'),
                'files_near_expiring' => $nearExpiring,
                'storage_used' => $storageUsed,
                'storage_used_formatted' => $this->humanSize($storageUsed),
                'storage_limit' => $storageLimit,
                'storage_limit_formatted' => '50 GB',
                'storage_used_percentage' => round($storageUsed / $storageLimit * 100, 2),
                'categories' => $top->map(fn ($c) => $c + ['size_formatted' => $this->humanSize($c['size'])])->values(),
                'format_counts' => $formats,
            ],
        ]);
    }

    /** File Details popup. */
    public function show($id)
    {
        $file = EcommerceCustomerFile::with('user')->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->present($file, DownloadSettingsService::get()),
        ]);
    }

    /** Download Activity Log popup. */
    public function logs($id)
    {
        $file = EcommerceCustomerFile::findOrFail($id);
        $logs = Schema::hasTable('ecommerce_download_logs')
            ? EcommerceDownloadLog::query()
                ->where('customer_file_id', $file->id)
                ->orderByDesc('created_at')
                ->limit(200)
                ->get()
            : collect();

        return response()->json([
            'success' => true,
            'data' => [
                'file' => [
                    'id' => $file->id,
                    'name' => $file->file_name,
                    'original_name' => basename((string) $file->file_path),
                    'size' => $this->humanSize($file->size_bytes),
                    'type' => $this->typeLabel($file),
                ],
                'logs_enabled' => DownloadSettingsService::get()['enable_download_logs'],
                'logs' => $logs->map(fn ($l) => [
                    'id' => $l->id,
                    'date' => optional($l->created_at)->format('M j, Y'),
                    'time' => optional($l->created_at)->format('h:i A'),
                    'ip_address' => $l->ip_address ?: '—',
                    'location' => $l->location ?: 'Unknown',
                    'device_type' => $l->device_type ?: 'desktop',
                    'os' => $l->os ?: 'Unknown OS',
                    'browser' => $l->browser ?: 'Unknown Browser',
                ])->values(),
            ],
        ]);
    }

    /** "Change Expiry" — null clears the per-file date (falls back to the setting). */
    public function updateExpiry(Request $request, $id)
    {
        $data = $request->validate(['expires_at' => 'nullable|date']);
        $file = EcommerceCustomerFile::with('user')->findOrFail($id);
        $file->expires_at = $data['expires_at'] ?? null;
        $file->save();

        return response()->json([
            'success' => true,
            'message' => 'Expiry date updated.',
            'data' => $this->present($file, DownloadSettingsService::get()),
        ]);
    }

    /** "Replace File" — swaps the stored file, keeps the record, history and recipient. */
    public function replace(Request $request, $id)
    {
        $settings = DownloadSettingsService::get();
        $request->validate(['file' => 'required|file|max:' . DownloadSettingsService::maxFileSizeKb($settings)]);
        $upload = $request->file('file');
        $ext = strtolower($upload->getClientOriginalExtension());
        if (! DownloadSettingsService::allowsExtension($ext, $settings)) {
            return response()->json(['success' => false, 'message' => strtoupper($ext) . ' files are not allowed by the Download Settings.'], 422);
        }

        $file = EcommerceCustomerFile::with('user')->findOrFail($id);
        $old = $file->file_path;
        $file->file_path = $upload->store('downloads/' . $file->user_id, 'public');
        $file->file_type = $ext;
        $file->size_bytes = $upload->getSize();
        $file->save();

        if ($old && $old !== $file->file_path && Storage::disk('public')->exists($old)) {
            Storage::disk('public')->delete($old);
        }

        return response()->json([
            'success' => true,
            'message' => 'File replaced.',
            'data' => $this->present($file, $settings),
        ]);
    }

    /** "Deactivate" / reactivate — inactive files are hidden from the customer. */
    public function updateStatus(Request $request, $id)
    {
        $data = $request->validate(['status' => 'required|in:Published,Inactive']);
        $file = EcommerceCustomerFile::with('user')->findOrFail($id);
        $file->status = $data['status'];
        $file->save();

        return response()->json([
            'success' => true,
            'message' => $data['status'] === 'Inactive' ? 'File deactivated.' : 'File reactivated.',
            'data' => $this->present($file, DownloadSettingsService::get()),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'category' => 'required|string',
            'file_name' => 'required|string',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'files' => 'required|array',
            'files.*' => 'file|max:' . DownloadSettingsService::maxFileSizeKb(),
            'download_limit' => 'nullable|integer|min:0',
            'expires_at' => 'nullable|date',
        ]);

        $settings = DownloadSettingsService::get();
        foreach ($request->file('files') as $file) {
            $ext = strtolower($file->getClientOriginalExtension());
            if (! DownloadSettingsService::allowsExtension($ext, $settings)) {
                return response()->json([
                    'success' => false,
                    'message' => strtoupper($ext ?: 'This') . ' files are not allowed by the Download Settings.',
                ], 422);
            }
        }

        $savedFiles = [];

        foreach ($request->file('files') as $file) {
            $path = $file->store('downloads/' . $request->user_id, 'public');
            $ext = strtolower($file->getClientOriginalExtension());
            $size = $file->getSize();

            $customerFile = EcommerceCustomerFile::create([
                'user_id' => $request->user_id,
                'file_name' => count($request->file('files')) > 1 ? $request->file_name . ' - ' . $file->getClientOriginalName() : $request->file_name,
                'file_path' => $path,
                'file_type' => $ext,
                'category' => $request->category,
                'size_bytes' => $size,
                'description' => $request->description,
                'notes' => $request->notes,
                'status' => 'Published',
                'download_limit' => $request->filled('download_limit') ? (int) $request->download_limit : null,
                'expires_at' => $request->filled('expires_at') ? $request->expires_at : null,
            ]);

            $savedFiles[] = $customerFile;
        }

        if ($settings['notify_new_files'] && $savedFiles) {
            try {
                UserNotification::create([
                    'user_id' => $request->user_id,
                    'category' => 'downloads',
                    'type' => 'download_new_files',
                    'title' => count($savedFiles) > 1 ? 'New files are ready to download' : 'A new file is ready to download',
                    'body' => '"' . $request->file_name . '" was published to your Downloads.',
                    'link' => '/downloads',
                    'data' => ['file_ids' => collect($savedFiles)->pluck('id')->all()],
                ]);
            } catch (\Throwable) {
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Files uploaded successfully.',
            'data' => $savedFiles,
        ]);
    }

    public function destroy($id)
    {
        $file = EcommerceCustomerFile::findOrFail($id);
        if (Storage::disk('public')->exists($file->file_path)) {
            Storage::disk('public')->delete($file->file_path);
        }
        $file->delete();

        return response()->json([
            'success' => true,
            'message' => 'File deleted successfully.',
        ]);
    }

    public function settings(Request $request)
    {
        if ($request->isMethod('post')) {
            $data = $request->validate([
                'max_downloads_limit' => 'nullable',
                'max_file_size' => 'nullable|integer|min:1|max:100000',
                'max_file_size_unit' => 'nullable|in:MB,GB',
                'download_expiry' => 'nullable|integer|min:0|max:3650',
                'auto_remove_expired' => 'nullable|boolean',
                'allowed_file_types' => 'nullable|array',
                'allowed_file_types.*' => 'string|max:12|regex:/^\.?[A-Za-z0-9]+$/',
                'notify_expiring' => 'nullable|boolean',
                'notify_expiring_days' => 'nullable|integer|min:1|max:60',
                'notify_limit_reached' => 'nullable|boolean',
                'notify_new_files' => 'nullable|boolean',
                'allow_preview' => 'nullable|boolean',
                'allow_print' => 'nullable|boolean',
                'enable_download_logs' => 'nullable|boolean',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Settings updated successfully.',
                'data' => DownloadSettingsService::save(array_filter($data, fn ($v) => $v !== null)),
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => DownloadSettingsService::get(),
        ]);
    }

    private function present(EcommerceCustomerFile $file, array $settings, array $businessRoles = ['business', 'business_user', 'business-customer', 'company', 'seller']): array
    {
        $user = $file->user;
        $isBusiness = $user && in_array($user->role, $businessRoles, true);
        $expiry = $this->effectiveExpiry($file, $settings);
        $limit = $file->download_limit ?? ($settings['max_downloads_limit'] > 0 ? $settings['max_downloads_limit'] : null);
        $ext = strtolower($file->file_type ?: pathinfo((string) $file->file_path, PATHINFO_EXTENSION));
        $url = $file->file_path ? url(Storage::url($file->file_path)) : null;

        $status = $file->status ?: 'Published';
        if (in_array($status, ['Inactive', 'Deactivated'], true)) {
            $status = 'Inactive';
        } elseif ($expiry && $expiry->isPast()) {
            $status = 'Expired';
        }

        return [
            'id' => $file->id,
            'user_type' => $isBusiness ? 'business' : 'customer',
            'customer' => [
                'id' => $file->user_id,
                'name' => optional($user)->name ?? 'User #' . $file->user_id,
                'business_name' => $user ? ($user->business_name ?? $user->company_name ?? null) : null,
                'email' => optional($user)->email ?? '',
                'avatar' => optional($user)->avatar ?? '',
                'is_business' => $isBusiness,
            ],
            'file_details' => [
                'name' => $file->file_name,
                'description' => $file->description,
            ],
            'name' => $file->file_name,
            'description' => $file->description,
            'category' => $file->category,
            'notes' => $file->notes,
            'type' => $this->typeLabel($file),
            'format_key' => $this->formatKey($file),
            'size' => $this->humanSize($file->size_bytes),
            'size_bytes' => (int) $file->size_bytes,
            'uploaded_on' => $file->created_at ? $file->created_at->format('M d, Y h:i A') : '',
            'published_date' => $file->created_at ? $file->created_at->format('M j, Y') : '',
            'published_time' => $file->created_at ? $file->created_at->format('h:i A') : '',
            'published_label' => $file->created_at ? $file->created_at->format('M j, Y – g:i A') : '',
            'expires_at' => $expiry?->toIso8601String(),
            'expiry_label' => $expiry ? $expiry->format('M j, Y – g:i A') : 'No Expiry',
            'has_custom_expiry' => $file->expires_at !== null,
            'download_limit' => $limit,
            'downloads' => (int) ($file->download_count ?? 0),
            'status' => $status,
            'raw_status' => $file->status ?: 'Published',
            'download_url' => $url,
            'thumbnail_url' => in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) ? $url : null,
            'is_pdf' => $ext === 'pdf',
        ];
    }

    private function effectiveExpiry(EcommerceCustomerFile $file, array $settings): ?\Carbon\Carbon
    {
        if ($file->expires_at) {
            return $file->expires_at->copy();
        }
        if ($settings['download_expiry'] > 0 && $file->created_at) {
            return $file->created_at->copy()->addDays($settings['download_expiry']);
        }

        return null;
    }

    private function typeLabel(EcommerceCustomerFile $file): string
    {
        return strtoupper($file->file_type ?: pathinfo((string) $file->file_path, PATHINFO_EXTENSION)) ?: 'FILE';
    }

    private function formatKey(EcommerceCustomerFile $file): string
    {
        $t = $this->typeLabel($file);
        if ($t === 'JPEG') {
            return 'JPG';
        }

        return in_array($t, ['PDF', 'PSD', 'AI', 'PNG', 'ZIP', 'DST', 'PES', 'JPG'], true) ? $t : 'OTHER';
    }

    private function humanSize($bytes)
    {
        if (! $bytes || $bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = floor(log($bytes, 1024));
        return round($bytes / pow(1024, $i), 1) . ' ' . $units[$i];
    }
}
