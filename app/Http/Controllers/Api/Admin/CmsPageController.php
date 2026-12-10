<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CmsPageContent;
use App\Models\CmsPageInquiry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Database storage for the CMS pages edited from Admin > CMS Pages
 * (About Us, Contact Us, Careers, Scholarships, Sponsorships, Financing, Corporate Account),
 * their image uploads, and the inquiry forms on Careers / Contact Us.
 */
class CmsPageController extends Controller
{
    // ---------------------------------------------------------------- page content

    /** GET /cms-pages/{pageKey} (public) — saved content, or null when never saved (website uses defaults). */
    public function show(string $pageKey): JsonResponse
    {
        if (!in_array($pageKey, CmsPageContent::PAGE_KEYS, true)) {
            return $this->notFound();
        }

        $row = CmsPageContent::where('page_key', $pageKey)->first();

        return response()->json([
            'success' => true,
            'data' => $row?->content,
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ]);
    }

    /** PUT /cms-pages/{pageKey} (admin) — replace the whole page content. */
    public function update(Request $request, string $pageKey): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }
        if (!in_array($pageKey, CmsPageContent::PAGE_KEYS, true)) {
            return $this->notFound();
        }

        $content = $request->json()->all();
        if (!is_array($content) || $content === []) {
            return response()->json(['success' => false, 'message' => 'Page content is required.'], 422);
        }

        $row = CmsPageContent::updateOrCreate(
            ['page_key' => $pageKey],
            ['content' => $content, 'updated_by' => $request->user()?->id]
        );

        return response()->json(['success' => true, 'data' => $row->content]);
    }

    /** DELETE /cms-pages/{pageKey} (admin) — restore defaults by removing the saved content. */
    public function destroy(Request $request, string $pageKey): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }
        if (!in_array($pageKey, CmsPageContent::PAGE_KEYS, true)) {
            return $this->notFound();
        }

        CmsPageContent::where('page_key', $pageKey)->delete();

        return response()->json(['success' => true, 'data' => null]);
    }

    /** POST /cms-pages/upload (admin) — store a CMS image on the public disk. */
    public function upload(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $request->validate([
            'file' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,gif,svg,avif', 'max:20480'],
            'folder' => ['nullable', 'string', 'max:64'],
        ]);

        $folder = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $request->input('folder', 'cms')) ?: 'cms';
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $base = Str::limit(preg_replace('/[^a-zA-Z0-9_-]/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'image', 30, '');
        $filename = $base . '_' . now()->format('YmdHis') . '_' . Str::random(6) . '.' . $ext;

        $path = $file->storeAs("cms/{$folder}", $filename, 'public');

        return response()->json([
            'success' => true,
            'url' => '/storage/' . $path,
            'path' => $path,
            'filename' => $filename,
        ]);
    }

    // ---------------------------------------------------------------- inquiries

    /** GET /cms-pages/{pageKey}/inquiries (admin) */
    public function inquiries(Request $request, string $pageKey): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }
        if (!in_array($pageKey, CmsPageInquiry::PAGE_KEYS, true)) {
            return $this->notFound();
        }

        $items = CmsPageInquiry::where('page_key', $pageKey)
            ->orderByDesc('id')
            ->limit(1000)
            ->get()
            ->map(fn (CmsPageInquiry $i) => $i->toPublicArray())
            ->values();

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** POST /cms-pages/{pageKey}/inquiries (public) — website form submission. */
    public function storeInquiry(Request $request, string $pageKey): JsonResponse
    {
        if (!in_array($pageKey, CmsPageInquiry::PAGE_KEYS, true)) {
            return $this->notFound();
        }

        $payload = collect($request->json()->all())
            ->except(['id', 'status', 'createdAt'])
            ->map(fn ($v) => is_scalar($v) || $v === null ? Str::limit(trim((string) $v), 5000, '') : null)
            ->filter(fn ($v) => $v !== null && $v !== '')
            ->all();

        $email = $payload['email'] ?? '';
        if ($payload === [] || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['success' => false, 'message' => 'Please enter a valid email address.'], 422);
        }

        $inquiry = CmsPageInquiry::create([
            'page_key' => $pageKey,
            'status' => $pageKey === 'contact-us' ? 'new' : null,
            'payload' => $payload,
        ]);

        return response()->json(['success' => true, 'data' => $inquiry->toPublicArray()], 201);
    }

    /** PATCH /cms-pages/{pageKey}/inquiries/{id} (admin) — change status. */
    public function updateInquiry(Request $request, string $pageKey, string $id): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $status = (string) $request->input('status');
        if (!in_array($status, CmsPageInquiry::STATUSES, true)) {
            return response()->json(['success' => false, 'message' => 'Invalid inquiry ID or status.'], 400);
        }

        $inquiry = CmsPageInquiry::where('page_key', $pageKey)->find($id);
        if (!$inquiry) {
            return response()->json(['success' => false, 'message' => 'Inquiry not found.'], 404);
        }

        $inquiry->update(['status' => $status]);

        return response()->json(['success' => true, 'data' => $inquiry->toPublicArray()]);
    }

    /** DELETE /cms-pages/{pageKey}/inquiries/{id} (admin) */
    public function destroyInquiry(Request $request, string $pageKey, string $id): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        CmsPageInquiry::where('page_key', $pageKey)->whereKey($id)->delete();

        return response()->json(['success' => true, 'message' => 'Inquiry deleted.']);
    }

    // ---------------------------------------------------------------- helpers

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        if (!$request->user()?->hasAdminAccess()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized. Only admins can manage CMS pages.'], 403);
        }

        return null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Unknown CMS page.'], 404);
    }
}
