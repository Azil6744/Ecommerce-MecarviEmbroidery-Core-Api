<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliatePageContent;
use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AffiliatePageController extends Controller
{
    public function index()
    {
        $siteSetting = SiteSetting::first();

        return response()->json([
            'success' => true,
            'data' => [
                'affiliate_page' => AffiliatePageContent::first(),
                'show_affiliates_page' => (bool) ($siteSetting?->show_affiliates_page ?? true),
            ],
        ], 200);
    }

    public function store(Request $request)
    {
        try {
            if (!$request->user()?->hasAdminAccess()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized. Only admins can manage affiliate page content.'], 403);
            }

            $content = AffiliatePageContent::first();
            $validated = $this->handleUploads($request, $this->validatedPayload($request), $content);

            if ($content) {
                $content->fill($validated);
                $content->save();
            } else {
                $content = AffiliatePageContent::create($validated);
            }

            return response()->json([
                'success' => true,
                'message' => 'Affiliate page content saved successfully.',
                'data' => ['affiliate_page' => $content->fresh()],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Affiliate page content save failed. Please try again.',
                'error' => config('app.debug') ? $e->getMessage() : 'An error occurred.',
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            if (!$request->user()?->hasAdminAccess()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized. Only admins can manage affiliate page content.'], 403);
            }

            $content = AffiliatePageContent::find($id);
            if (!$content) {
                return response()->json(['success' => false, 'message' => 'Affiliate page content not found.'], 404);
            }

            $validated = $this->handleUploads($request, $this->validatedPayload($request), $content);
            $content->fill($validated);
            $content->save();

            return response()->json([
                'success' => true,
                'message' => 'Affiliate page content updated successfully.',
                'data' => ['affiliate_page' => $content->fresh()],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Affiliate page content update failed. Please try again.',
                'error' => config('app.debug') ? $e->getMessage() : 'An error occurred.',
            ], 500);
        }
    }

    private function validatedPayload(Request $request): array
    {
        $jsonFields = [
            'backgrounds',
            'hero',
            'intro_strip',
            'earn_on_section',
            'earn_on_items',
            'how_it_works_section',
            'how_it_works_steps',
            'benefits_section',
            'benefits',
            'earnings_potential',
            'dashboard_preview',
            'grow_earnings',
            'resources_section',
            'resources',
            'bottom_cta',
        ];

        foreach ($jsonFields as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $request->merge([$field => $decoded]);
                }
            }
        }

        $rules = [];
        foreach ($jsonFields as $field) {
            $rules[$field] = ['nullable', 'array'];
        }

        $rules['hero_image'] = ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:51200'];
        $rules['hero_bg_image'] = ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:51200'];
        $rules['benefits_bg_image'] = ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:51200'];
        $rules['intro_image'] = ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:51200'];
        $rules['dashboard_image'] = ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:51200'];

        for ($i = 0; $i < 10; $i++) {
            $rules["earn_on_image_{$i}"] = ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:51200'];
        }

        return $request->validate($rules);
    }

    private function handleUploads(Request $request, array $validated, ?AffiliatePageContent $existing): array
    {
        if ($request->hasFile('hero_image')) {
            $this->deleteStoredImage($existing?->hero['image'] ?? null);
            $validated['hero'] = $validated['hero'] ?? ($existing?->hero ?? []);
            $validated['hero']['image'] = $request->file('hero_image')->store('affiliate-page', 'public');
        }

        if ($request->hasFile('hero_bg_image')) {
            $this->deleteStoredImage($existing?->backgrounds['hero_bg_image'] ?? null);
            $validated['backgrounds'] = $validated['backgrounds'] ?? ($existing?->backgrounds ?? []);
            $validated['backgrounds']['hero_bg_image'] = $request->file('hero_bg_image')->store('affiliate-page', 'public');
        }

        if ($request->hasFile('benefits_bg_image')) {
            $this->deleteStoredImage($existing?->backgrounds['benefits_bg_image'] ?? null);
            $validated['backgrounds'] = $validated['backgrounds'] ?? ($existing?->backgrounds ?? []);
            $validated['backgrounds']['benefits_bg_image'] = $request->file('benefits_bg_image')->store('affiliate-page', 'public');
        }

        if ($request->hasFile('intro_image')) {
            $this->deleteStoredImage($existing?->intro_strip['image'] ?? null);
            $validated['intro_strip'] = $validated['intro_strip'] ?? ($existing?->intro_strip ?? []);
            $validated['intro_strip']['image'] = $request->file('intro_image')->store('affiliate-page', 'public');
        }

        if ($request->hasFile('dashboard_image')) {
            $this->deleteStoredImage($existing?->dashboard_preview['image'] ?? null);
            $validated['dashboard_preview'] = $validated['dashboard_preview'] ?? ($existing?->dashboard_preview ?? []);
            $validated['dashboard_preview']['image'] = $request->file('dashboard_image')->store('affiliate-page', 'public');
        }

        for ($i = 0; $i < 10; $i++) {
            $key = "earn_on_image_{$i}";
            if ($request->hasFile($key)) {
                $items = $validated['earn_on_items'] ?? ($existing?->earn_on_items ?? []);
                if (isset($items[$i])) {
                    $this->deleteStoredImage($existing?->earn_on_items[$i]['image'] ?? null);
                    $items[$i]['image'] = $request->file($key)->store('affiliate-page', 'public');
                    $validated['earn_on_items'] = $items;
                }
            }
            unset($validated[$key]);
        }

        unset($validated['hero_image'], $validated['hero_bg_image'], $validated['benefits_bg_image'], $validated['intro_image'], $validated['dashboard_image']);

        return $validated;
    }

    private function deleteStoredImage(?string $path): void
    {
        if (!$path || str_starts_with($path, '/assets/') || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
