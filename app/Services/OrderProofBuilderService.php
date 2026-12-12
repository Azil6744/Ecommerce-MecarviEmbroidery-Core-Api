<?php

namespace App\Services;

use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderProof;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin "Add Order Proof" popup (user mockup 2026-12-08).
 *
 * Holds the option lists and templates the popup offers, validates what it posts and saves the
 * proof: the main fields go to columns, the builder sections to `details`:
 *   checklist[] {id,text,required}, final_confirmation,
 *   uploads[] {id,name,path,size,mime,view_option,primary},
 *   mockups[] {id,title,name,path,size,order_item_id,position,width,height},
 *   digitizing {sections[] {id,title,fields[] {id,type,label,required,value,unit,width,height,colors[],options[]}}, notes},
 *   deliverables[] {id,name,display_name,category,description,permission,path,size,mime},
 *   item_ids[], design_description, total_files, total_size.
 * Download permissions of deliverables are enforced by {@see deliverableAccess()}.
 */
class OrderProofBuilderService
{
    public const MAX_KB = 51200; // 50 MB

    public const VIEW_OPTIONS = ['Normal View', 'Stitch View', '3D View', 'Hoop View'];

    public const POSITIONS = [
        'Left Chest', 'Right Chest', 'Front Center', 'Full Front', 'Left Sleeve', 'Right Sleeve',
        'Upper Back', 'Full Back', 'Back Neck', 'Cap Front', 'Cap Side', 'Cap Back', 'Pocket', 'Custom',
    ];

    public const CATEGORIES = [
        'Digitizing Proof', 'Mockup', 'Machine File', 'Thread Color Chart', 'Production Sheet', 'Vector Artwork', 'Other',
    ];

    public const PERMISSIONS = [
        'immediate' => 'Available immediately',
        'after_approval' => 'Available after approval',
        'after_payment' => 'Available after full payment',
        'preview_only' => 'Preview only (No download)',
    ];

    public const FIELD_TYPES = ['text', 'number', 'color', 'dimensions', 'dropdown', 'textarea', 'section'];

    public const TIMEZONES = [
        'Pacific/Honolulu' => '(UTC-10:00) Hawaii Time',
        'America/Anchorage' => '(UTC-09:00) Alaska Time',
        'America/Los_Angeles' => '(UTC-08:00) Pacific Time',
        'America/Denver' => '(UTC-07:00) Mountain Time',
        'America/Chicago' => '(UTC-06:00) Central Time',
        'America/New_York' => '(UTC-05:00) Eastern Time',
        'America/Halifax' => '(UTC-04:00) Atlantic Time',
        'UTC' => '(UTC+00:00) Coordinated Universal Time',
        'Europe/London' => '(UTC+00:00) London',
        'Europe/Paris' => '(UTC+01:00) Central European Time',
        'Asia/Dubai' => '(UTC+04:00) Gulf Time',
        'Asia/Karachi' => '(UTC+05:00) Pakistan Time',
        'Asia/Kolkata' => '(UTC+05:30) India Time',
        'Asia/Singapore' => '(UTC+08:00) Singapore Time',
        'Australia/Sydney' => '(UTC+10:00) Sydney',
    ];

    public const DEFAULT_CONFIRMATION = 'I confirm that I have reviewed and verified all checklist items above.';

    /* ------------------------------------------------------------------ options */

    public function options(?EcommerceOrder $order): array
    {
        $payload = [
            'reference_code' => $this->nextReference(),
            'view_options' => self::VIEW_OPTIONS,
            'positions' => self::POSITIONS,
            'categories' => self::CATEGORIES,
            'permissions' => collect(self::PERMISSIONS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'timezones' => collect(self::TIMEZONES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'default_timezone' => 'America/New_York',
            'field_types' => self::FIELD_TYPES,
            'checklist_templates' => $this->checklistTemplates(),
            'digitizing_templates' => $this->digitizingTemplates(),
            'final_confirmation' => self::DEFAULT_CONFIRMATION,
            'max_file_mb' => self::MAX_KB / 1024,
            'order' => null,
        ];

        if ($order) {
            $payload['order'] = $this->orderSummary($order);
        }

        return $payload;
    }

    public function orderSummary(EcommerceOrder $order): array
    {
        $order->loadMissing(['items.product', 'user', 'proofs']);
        $proofs = $order->proofs;
        $usedRevisions = $proofs->whereIn('status', ['revision_requested', 'rejected'])->count();
        // One proof waiting for changes: the next proof is its next version.
        $waiting = $proofs->whereIn('status', ['revision_requested', 'rejected'])->values();
        $nextVersion = $waiting->count() === 1
            ? (int) substr(OrderProofRevisionService::versionOf($waiting[0]), 1) + 1
            : $proofs->count() + 1;

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name ?: ($order->user?->name ?: 'Customer'),
            'order_date' => optional($order->created_at)->toIso8601String(),
            'payment_status' => $order->payment_status,
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'label' => $this->itemLabel($item),
                'name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'image' => $this->itemImage($item),
            ])->values(),
            'next_version' => 'V' . $nextVersion,
            'used_revisions' => $usedRevisions,
            'existing_files' => $this->existingFiles($order),
        ];
    }

    public function nextReference(): string
    {
        do {
            $code = 'PRF-' . random_int(10000, 99999);
        } while (EcommerceOrderProof::where('reference_code', $code)->exists());

        return $code;
    }

    private function itemLabel($item): string
    {
        $opts = is_array($item->product_options) ? $item->product_options : [];
        $color = $opts['color'] ?? $opts['Color'] ?? $opts['colour'] ?? null;
        if (is_array($color)) {
            $color = $color['name'] ?? $color['label'] ?? null;
        }
        $name = (string) ($item->product_name ?: 'Item');

        return $name . ($color ? ' – ' . $color : '') . ' (Qty: ' . (int) $item->quantity . ')';
    }

    private function itemImage($item): ?string
    {
        $opts = is_array($item->product_options) ? $item->product_options : [];
        $image = $opts['image'] ?? $opts['product_image'] ?? null;
        if (! $image && $item->product) {
            $images = Arr::wrap($item->product->images ?? []);
            $first = $images[0] ?? null;
            $image = is_array($first) ? ($first['url'] ?? $first['path'] ?? null) : $first;
        }

        return is_string($image) ? EcommerceOrderProof::normalizeStorageUrl($image) : null;
    }

    /** Files already uploaded on this order's other proofs ("Choose Existing Files"). */
    private function existingFiles(EcommerceOrder $order): array
    {
        $seen = [];
        $out = [];
        foreach ($order->proofs as $proof) {
            $details = $proof->details ?? [];
            $meta = $proof->metadata ?? [];
            $groups = [
                ['Proof Upload', $details['uploads'] ?? []],
                ['Mockup', $details['mockups'] ?? []],
                ['Deliverable', $details['deliverables'] ?? []],
                ['Proof File', $meta['files'] ?? []],
            ];
            foreach ($groups as [$source, $files]) {
                foreach ((array) $files as $file) {
                    $path = is_array($file) ? ($file['path'] ?? null) : null;
                    if (! $path || isset($seen[$path]) || str_starts_with((string) $path, 'proofs/sample-proof')) {
                        continue;
                    }
                    $seen[$path] = true;
                    $out[] = [
                        'path' => $path,
                        'name' => $file['name'] ?? basename($path),
                        'size' => (int) ($file['size_bytes'] ?? (is_numeric($file['size'] ?? null) ? $file['size'] : 0)),
                        'mime' => $file['mime'] ?? null,
                        'url' => EcommerceOrderProof::normalizeStorageUrl($path),
                        'source' => $source . ' · ' . ($proof->reference_code ?: ('Proof #' . $proof->id)),
                    ];
                }
            }
        }

        return $out;
    }

    public function checklistTemplates(): array
    {
        return [
            [
                'id' => 'standard',
                'name' => 'Standard Embroidery Proof',
                'items' => [
                    ['text' => 'Verify design accuracy and spelling.', 'required' => true],
                    ['text' => 'Confirm the size and dimensions are correct.', 'required' => true],
                    ['text' => 'Check the stitch type and stitch quality.', 'required' => true],
                    ['text' => 'Verify the thread colors and placement.', 'required' => true],
                    ['text' => 'Review the mockup and position(s).', 'required' => false],
                    ['text' => 'Confirm this proof is ready for production.', 'required' => true],
                ],
            ],
            [
                'id' => 'quick',
                'name' => 'Quick Review',
                'items' => [
                    ['text' => 'Verify design accuracy and spelling.', 'required' => true],
                    ['text' => 'Confirm the size and placement.', 'required' => true],
                    ['text' => 'Confirm this proof is ready for production.', 'required' => true],
                ],
            ],
            [
                'id' => 'patch',
                'name' => 'Patch / Badge Proof',
                'items' => [
                    ['text' => 'Verify the patch shape and border type.', 'required' => true],
                    ['text' => 'Confirm the patch size and backing.', 'required' => true],
                    ['text' => 'Verify the thread and twill colors.', 'required' => true],
                    ['text' => 'Review the text and small details.', 'required' => false],
                    ['text' => 'Confirm this proof is ready for production.', 'required' => true],
                ],
            ],
        ];
    }

    /** Variable Settings type that holds the admin's digitizing templates (Admin > Variable Settings > Order Proofs). */
    public const TEMPLATE_TYPE = 'digitizing_templates';

    public const TEMPLATE_GROUP = 'order_proofs';

    /**
     * The digitizing templates the popup offers (and preloads, first one), as entered on the
     * Variable Settings page. Only active templates, in their sort order.
     */
    public function digitizingTemplates(): array
    {
        return \App\Models\VariableSetting::where('type', self::TEMPLATE_TYPE)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => [
                'id' => 'vs-' . $row->id,
                'name' => $row->name,
                'sections' => $this->cleanTemplateSections((array) (($row->extra_data ?? [])['sections'] ?? [])),
            ])
            ->values()
            ->all();
    }

    /** Sections of a stored template, cleaned the same way as a saved proof (field ids dropped). */
    public function cleanTemplateSections(array $sections): array
    {
        $out = [];
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            $fields = [];
            foreach ((array) ($section['fields'] ?? []) as $field) {
                $clean = $this->cleanField($field);
                if ($clean) {
                    unset($clean['id']);
                    $fields[] = $clean;
                }
            }
            $out[] = ['title' => mb_substr(trim((string) ($section['title'] ?? '')) ?: 'Details', 0, 120), 'fields' => $fields];
        }

        return $out;
    }

    /**
     * Customers and businesses for the popup's search box, each with their orders (newest first).
     * Matches registered accounts (name, email, business name) and guest orders (customer name / email).
     */
    public function searchCustomers(string $search): array
    {
        $search = trim($search);
        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';

        $orders = EcommerceOrder::query()
            ->with('user:id,name,email,business_name')
            ->when($search !== '', function ($q) use ($like, $term) {
                $q->where(function ($w) use ($like, $term) {
                    $w->where('customer_name', $like, $term)
                        ->orWhere('customer_email', $like, $term)
                        ->orWhere('company_name', $like, $term)
                        ->orWhere('order_number', $like, $term)
                        ->orWhereHas('user', fn ($u) => $u->where('name', $like, $term)->orWhere('email', $like, $term)->orWhere('business_name', $like, $term));
                });
            })
            ->orderByDesc('created_at')
            ->limit(300)
            ->get(['id', 'order_number', 'user_id', 'customer_name', 'customer_email', 'company_name', 'created_at']);

        $groups = [];
        foreach ($orders as $order) {
            $user = $order->user;
            $key = $user ? 'u' . $user->id : 'g' . strtolower(trim((string) $order->customer_email ?: (string) $order->customer_name));
            if (! isset($groups[$key])) {
                $company = $user ? trim((string) $user->business_name) : trim((string) $order->company_name);
                $business = $company !== '';
                $person = $user?->name ?: ($order->customer_name ?: 'Guest');
                $groups[$key] = [
                    'key' => $key,
                    'name' => $business ? $company : $person,
                    'contact' => $business ? $person : null,
                    'email' => $user?->email ?: $order->customer_email,
                    'type' => $business ? 'business' : 'customer',
                    'orders' => [],
                ];
            }
            if (count($groups[$key]['orders']) < 50) {
                $groups[$key]['orders'][] = [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_date' => optional($order->created_at)->toIso8601String(),
                ];
            }
        }

        return array_slice(array_values($groups), 0, 20);
    }

    /** Built-in templates; copied into Variable Settings once by a migration so the admin can edit them. */
    public static function defaultDigitizingTemplates(): array
    {
        $dropdown = fn (string $label, array $options, string $value, bool $required = true) => [
            'type' => 'dropdown', 'label' => $label, 'required' => $required, 'options' => $options, 'value' => $value,
        ];

        return [
            [
                'id' => 'embroidery',
                'name' => 'Embroidery Specifications',
                'sections' => [[
                    'title' => 'Embroidery Specifications',
                    'fields' => [
                        ['type' => 'number', 'label' => 'Stitch Count', 'required' => true, 'value' => ''],
                        $dropdown('Stitch Type', ['Satin, Fill & Running', 'Satin', 'Fill (Tatami)', 'Running', 'Satin & Fill'], 'Satin, Fill & Running'),
                        $dropdown('Technique', ['Standard Embroidery', '3D Puff', 'Appliqué', 'Chenille', 'Flat + 3D Puff'], 'Standard Embroidery'),
                        $dropdown('Thread Brand', ['Madeira', 'Isacord', 'Robison-Anton', 'Gunold', 'Marathon'], 'Madeira'),
                        ['type' => 'color', 'label' => 'Thread Colors', 'required' => true, 'colors' => []],
                        $dropdown('Thread Material', ['Polyester', 'Rayon', 'Cotton', 'Metallic'], 'Polyester'),
                        $dropdown('Fabric Type', ['Polo – Piqué', 'Cotton Twill', 'Jersey Knit', 'Fleece', 'Denim', 'Canvas', 'Structured Cap'], 'Polo – Piqué'),
                        $dropdown('Backing/Stabilizer', ['Cut-Away', 'Tear-Away', 'Wash-Away', 'No-Show Mesh'], 'Cut-Away'),
                        ['type' => 'dimensions', 'label' => 'Design Size', 'required' => true, 'width' => '', 'height' => '', 'unit' => 'Inches'],
                        $dropdown('Placement', self::POSITIONS, 'Left Chest'),
                    ],
                ]],
            ],
            [
                'id' => 'patch',
                'name' => 'Patch Specifications',
                'sections' => [[
                    'title' => 'Patch Specifications',
                    'fields' => [
                        $dropdown('Patch Type', ['Embroidered', 'Woven', 'Chenille', 'PVC'], 'Embroidered'),
                        $dropdown('Border', ['Merrowed', 'Hot-Cut', 'Laser-Cut'], 'Merrowed'),
                        $dropdown('Backing', ['Iron-On', 'Sew-On', 'Velcro', 'Adhesive'], 'Iron-On'),
                        ['type' => 'dimensions', 'label' => 'Patch Size', 'required' => true, 'width' => '', 'height' => '', 'unit' => 'Inches'],
                        ['type' => 'color', 'label' => 'Thread Colors', 'required' => true, 'colors' => []],
                        ['type' => 'number', 'label' => 'Embroidery Coverage (%)', 'required' => false, 'value' => ''],
                    ],
                ]],
            ],
            [
                'id' => 'cap',
                'name' => 'Cap Embroidery',
                'sections' => [[
                    'title' => 'Cap Embroidery',
                    'fields' => [
                        ['type' => 'number', 'label' => 'Stitch Count', 'required' => true, 'value' => ''],
                        $dropdown('Technique', ['Standard Embroidery', '3D Puff', 'Flat + 3D Puff'], '3D Puff'),
                        $dropdown('Cap Style', ['Structured', 'Unstructured', 'Trucker', 'Snapback'], 'Structured'),
                        ['type' => 'color', 'label' => 'Thread Colors', 'required' => true, 'colors' => []],
                        ['type' => 'dimensions', 'label' => 'Design Size', 'required' => true, 'width' => '', 'height' => '', 'unit' => 'Inches'],
                        $dropdown('Placement', ['Cap Front', 'Cap Side', 'Cap Back'], 'Cap Front'),
                    ],
                ]],
            ],
        ];
    }

    /* ------------------------------------------------------------------ save */

    /**
     * Creates the proof as a Draft from the popup's multipart post: `payload` (JSON) plus
     * `files[<key>]`, where each upload/mockup/deliverable names its `file_key`.
     */
    public function create(Request $request, EcommerceOrder $order): EcommerceOrderProof
    {
        $data = json_decode((string) $request->input('payload', ''), true);
        if (! is_array($data)) {
            throw ValidationException::withMessages(['payload' => 'The proof data is missing.']);
        }

        $files = $request->file('files', []);
        $order->loadMissing('items');
        $itemIds = $order->items->pluck('id')->map(fn ($id) => (int) $id)->all();
        $errors = [];
        $req = function (string $key, $value, string $message) use (&$errors) {
            if ($value === null || (is_string($value) && trim($value) === '') || (is_array($value) && count($value) === 0)) {
                $errors[$key] = $message;
            }
        };

        // Proof information
        $name = trim((string) ($data['proof_name'] ?? ''));
        $version = strtoupper(trim((string) ($data['version'] ?? '')));
        $req('proof_name', $name, 'Enter the proof name.');
        $req('version', $version, 'Choose the proof version.');
        if (mb_strlen($name) > 255) {
            $errors['proof_name'] = 'The proof name may not be longer than 255 characters.';
        }
        if ($version !== '' && ! preg_match('/^V\d{1,3}$/', $version)) {
            $errors['version'] = 'The proof version must look like V1, V2…';
        }
        $limit = $data['revision_limit'] ?? null;
        if (! is_numeric($limit) || (int) $limit < 0 || (int) $limit > 50) {
            $errors['revision_limit'] = 'The revision limit must be a number from 0 to 50.';
        }
        $tz = (string) ($data['timezone'] ?? '');
        if (! array_key_exists($tz, self::TIMEZONES)) {
            $errors['timezone'] = 'Choose the deadline timezone.';
        }
        $deadline = null;
        try {
            $deadline = Carbon::createFromFormat('Y-m-d H:i', trim(($data['deadline_date'] ?? '') . ' ' . ($data['deadline_time'] ?? '')), $tz ?: 'UTC');
        } catch (\Throwable) {
            $deadline = null;
        }
        if (! $deadline) {
            $errors['deadline'] = 'Enter the approval deadline date and time.';
        } elseif ($deadline->isPast()) {
            $errors['deadline'] = 'The approval deadline must be in the future.';
        }
        $selectedItems = array_values(array_unique(array_map('intval', (array) ($data['item_ids'] ?? []))));
        if (! $selectedItems) {
            $errors['item_ids'] = 'Choose at least one order item.';
        } elseif (array_diff($selectedItems, $itemIds)) {
            $errors['item_ids'] = 'One of the chosen items is not on this order.';
        }
        $description = trim((string) ($data['design_description'] ?? ''));
        $req('design_description', $description, 'Enter the design description.');

        // Checklist
        $checklist = [];
        foreach ((array) ($data['checklist'] ?? []) as $i => $row) {
            $text = trim((string) ($row['text'] ?? ''));
            if ($text === '') {
                $errors["checklist.$i"] = 'Checklist item ' . ($i + 1) . ' is empty.';
                continue;
            }
            $checklist[] = ['id' => (string) ($row['id'] ?? Str::uuid()), 'text' => mb_substr($text, 0, 500), 'required' => (bool) ($row['required'] ?? true)];
        }
        $confirmation = trim((string) ($data['final_confirmation'] ?? '')) ?: self::DEFAULT_CONFIRMATION;

        // Proof uploads
        $uploads = [];
        foreach ((array) ($data['uploads'] ?? []) as $i => $row) {
            $stored = $this->storeFile($row, $files, 'order-proofs/uploads', ['jpg', 'jpeg', 'png', 'pdf'], "uploads.$i", $errors, 'JPG, PNG or PDF');
            if (! $stored) {
                continue;
            }
            $view = (string) ($row['view_option'] ?? '');
            if (! in_array($view, self::VIEW_OPTIONS, true)) {
                $errors["uploads.$i.view_option"] = 'Choose the view option for ' . $stored['name'] . '.';
            }
            $uploads[] = $stored + ['id' => (string) ($row['id'] ?? Str::uuid()), 'view_option' => $view, 'primary' => (bool) ($row['primary'] ?? false)];
        }
        if (! $uploads && ! isset($errors['uploads'])) {
            $errors['uploads'] = 'Upload at least one proof image.';
        }
        if ($uploads && collect($uploads)->where('primary', true)->count() !== 1) {
            foreach ($uploads as $k => $u) {
                $uploads[$k]['primary'] = $k === 0;
            }
        }

        // Mockups
        $mockups = [];
        foreach ((array) ($data['mockups'] ?? []) as $i => $row) {
            $stored = $this->storeFile($row, $files, 'order-proofs/mockups', ['jpg', 'jpeg', 'png', 'webp'], "mockups.$i", $errors, 'JPG, PNG or WEBP');
            if (! $stored) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? '')) ?: 'Mockup ' . ($i + 1);
            $itemId = (int) ($row['order_item_id'] ?? 0);
            if (! in_array($itemId, $itemIds, true)) {
                $errors["mockups.$i.order_item_id"] = "Choose the order item for \"$title\".";
            }
            $position = (string) ($row['position'] ?? '');
            if (! in_array($position, self::POSITIONS, true)) {
                $errors["mockups.$i.position"] = "Choose the position for \"$title\".";
            }
            $w = $row['width'] ?? null;
            $h = $row['height'] ?? null;
            if (! is_numeric($w) || ! is_numeric($h) || $w <= 0 || $h <= 0) {
                $errors["mockups.$i.size"] = "Enter the size (W x H) for \"$title\".";
            }
            $mockups[] = $stored + [
                'id' => (string) ($row['id'] ?? Str::uuid()),
                'title' => mb_substr($title, 0, 120),
                'order_item_id' => $itemId,
                'position' => $position,
                'width' => is_numeric($w) ? round((float) $w, 2) : null,
                'height' => is_numeric($h) ? round((float) $h, 2) : null,
            ];
        }

        // Digitizing details
        $sections = [];
        foreach ((array) ($data['digitizing']['sections'] ?? []) as $s => $section) {
            $fields = [];
            foreach ((array) ($section['fields'] ?? []) as $f => $field) {
                $clean = $this->cleanField($field);
                if (! $clean) {
                    continue;
                }
                if ($clean['required'] && ! $this->fieldFilled($clean)) {
                    $errors["digitizing.$s.$f"] = 'Fill in "' . $clean['label'] . '" in Digitizing Details.';
                }
                $fields[] = $clean;
            }
            $sections[] = [
                'id' => (string) ($section['id'] ?? Str::uuid()),
                'title' => mb_substr(trim((string) ($section['title'] ?? '')) ?: 'Section ' . ($s + 1), 0, 120),
                'fields' => $fields,
            ];
        }
        $digitizingNotes = mb_substr(trim((string) ($data['digitizing']['notes'] ?? '')), 0, 5000);

        // File deliverables
        $deliverables = [];
        foreach ((array) ($data['deliverables'] ?? []) as $i => $row) {
            $stored = $this->storeFile($row, $files, 'order-proofs/deliverables', null, "deliverables.$i", $errors, null);
            if (! $stored) {
                continue;
            }
            $display = trim((string) ($row['display_name'] ?? ''));
            if ($display === '') {
                $errors["deliverables.$i.display_name"] = 'Enter the display name for ' . $stored['name'] . '.';
            }
            $category = (string) ($row['category'] ?? '');
            if (! in_array($category, self::CATEGORIES, true)) {
                $errors["deliverables.$i.category"] = 'Choose the category for ' . $stored['name'] . '.';
            }
            $permission = (string) ($row['permission'] ?? '');
            if (! array_key_exists($permission, self::PERMISSIONS)) {
                $errors["deliverables.$i.permission"] = 'Choose the download permission for ' . $stored['name'] . '.';
            }
            $deliverables[] = $stored + [
                'id' => (string) ($row['id'] ?? Str::uuid()),
                'display_name' => mb_substr($display, 0, 120),
                'category' => $category,
                'description' => mb_substr(trim((string) ($row['description'] ?? '')), 0, 500),
                'permission' => $permission,
            ];
        }

        if ($errors) {
            $this->discardStored($uploads, $mockups, $deliverables);
            throw ValidationException::withMessages($errors);
        }
        $strip = fn (array $rows) => array_map(fn ($r) => Arr::except($r, ['stored_now']), $rows);
        [$uploads, $mockups, $deliverables] = [$strip($uploads), $strip($mockups), $strip($deliverables)];

        $primary = collect($uploads)->firstWhere('primary', true) ?? $uploads[0];
        $firstImage = collect($uploads)->first(fn ($u) => str_starts_with((string) $u['mime'], 'image/'));
        $totalSize = collect($deliverables)->sum('size');
        $firstItem = $order->items->firstWhere('id', $selectedItems[0]);

        $reference = strtoupper(trim((string) ($data['reference_code'] ?? '')));
        if (! preg_match('/^PRF-\d{5}$/', $reference) || EcommerceOrderProof::where('reference_code', $reference)->exists()) {
            $reference = $this->nextReference();
        }

        $toFile = fn (array $f) => [
            'name' => $f['name'],
            'size' => $this->humanSize($f['size']),
            'size_bytes' => $f['size'],
            'path' => $f['path'],
            'url' => EcommerceOrderProof::normalizeStorageUrl($f['path']),
            'uploaded_at' => now()->toIso8601String(),
        ];

        return DB::transaction(fn () => EcommerceOrderProof::create([
            'order_id' => $order->id,
            'reference_code' => $reference,
            'proof_type' => 'Embroidery Proof',
            'title' => $name,
            'version' => $version,
            'revision_limit' => (int) $limit,
            'file_path' => $primary['path'],
            'preview_file_path' => ($firstImage ?? $primary)['path'],
            'status' => 'draft',
            'expires_at' => $deadline->copy()->utc(),
            'deadline_timezone' => $tz,
            'metadata' => [
                'version' => $version,
                'proof_version' => $version,
                'internal_notes' => mb_substr(trim((string) ($data['internal_notes'] ?? '')), 0, 5000),
                'product_name' => $firstItem?->product_name,
                'item_count' => count($selectedItems),
                'placement' => $mockups[0]['position'] ?? null,
                'files' => array_map($toFile, $uploads),
                'preview_images' => array_values(array_map(fn ($m) => [
                    'id' => $m['id'],
                    'label' => $m['title'] ?? ($m['view_option'] ?? pathinfo($m['name'], PATHINFO_FILENAME)),
                    'path' => $m['path'],
                    'url' => EcommerceOrderProof::normalizeStorageUrl($m['path']),
                ], array_merge(array_filter($uploads, fn ($u) => str_starts_with((string) $u['mime'], 'image/')), $mockups))),
                'created_by' => $request->user()?->name,
            ],
            'details' => [
                'item_ids' => $selectedItems,
                'design_description' => mb_substr($description, 0, 5000),
                'checklist' => $checklist,
                'final_confirmation' => mb_substr($confirmation, 0, 500),
                'uploads' => $uploads,
                'mockups' => $mockups,
                'digitizing' => ['sections' => $sections, 'notes' => $digitizingNotes],
                'deliverables' => $deliverables,
                'total_files' => count($deliverables),
                'total_size' => $totalSize,
            ],
        ]));
    }

    /** Stores the posted file for one row, or reuses an existing file of this order. */
    private function storeFile(array $row, array $files, string $dir, ?array $extensions, string $key, array &$errors, ?string $typesLabel): ?array
    {
        $fileKey = (string) ($row['file_key'] ?? '');
        $file = $fileKey !== '' ? ($files[$fileKey] ?? null) : null;

        if ($file instanceof UploadedFile) {
            if (! $file->isValid()) {
                $errors[$key] = $file->getClientOriginalName() . ' did not upload.';
                return null;
            }
            if ($file->getSize() > self::MAX_KB * 1024) {
                $errors[$key] = $file->getClientOriginalName() . ' is larger than 50 MB.';
                return null;
            }
            $ext = strtolower($file->getClientOriginalExtension());
            if ($extensions && ! in_array($ext, $extensions, true)) {
                $errors[$key] = $file->getClientOriginalName() . " must be a $typesLabel file.";
                return null;
            }
            if (in_array($ext, ['php', 'phtml', 'phar', 'exe', 'sh', 'bat', 'js', 'html', 'htm', 'svg'], true)) {
                $errors[$key] = $file->getClientOriginalName() . ' is not an allowed file type.';
                return null;
            }

            return [
                'name' => mb_substr($file->getClientOriginalName(), 0, 200),
                'path' => $file->store($dir, 'public'),
                'size' => (int) $file->getSize(),
                'mime' => $file->getMimeType() ?: $file->getClientMimeType(),
                'stored_now' => true,
            ];
        }

        $existing = (string) ($row['existing_path'] ?? '');
        if ($existing !== '' && str_starts_with($existing, 'order-proofs/') && ! str_contains($existing, '..')
            && \Illuminate\Support\Facades\Storage::disk('public')->exists($existing)) {
            $ext = strtolower(pathinfo($existing, PATHINFO_EXTENSION));
            if ($extensions && ! in_array($ext, $extensions, true)) {
                $errors[$key] = basename($existing) . " must be a $typesLabel file.";
                return null;
            }
            $disk = \Illuminate\Support\Facades\Storage::disk('public');

            return [
                'name' => mb_substr((string) ($row['name'] ?? basename($existing)), 0, 200),
                'path' => $existing,
                'size' => (int) $disk->size($existing),
                'mime' => $disk->mimeType($existing) ?: null,
            ];
        }

        $errors[$key] = 'A file is missing' . (! empty($row['name']) ? ' (' . $row['name'] . ')' : '') . '. Upload it again.';
        return null;
    }

    private function discardStored(array ...$groups): void
    {
        foreach ($groups as $rows) {
            foreach ($rows as $row) {
                if (! empty($row['stored_now'])) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($row['path']);
                }
            }
        }
    }

    private function cleanField($field): ?array
    {
        if (! is_array($field)) {
            return null;
        }
        $type = (string) ($field['type'] ?? '');
        if (! in_array($type, self::FIELD_TYPES, true) || $type === 'section') {
            return null;
        }
        $clean = [
            'id' => (string) ($field['id'] ?? Str::uuid()),
            'type' => $type,
            'label' => mb_substr(trim((string) ($field['label'] ?? '')) ?: 'Field', 0, 120),
            'required' => (bool) ($field['required'] ?? false),
        ];
        switch ($type) {
            case 'dimensions':
                $clean['width'] = is_numeric($field['width'] ?? null) ? (string) $field['width'] : '';
                $clean['height'] = is_numeric($field['height'] ?? null) ? (string) $field['height'] : '';
                $clean['unit'] = in_array($field['unit'] ?? '', ['Inches', 'cm', 'mm'], true) ? $field['unit'] : 'Inches';
                foreach (['width_label', 'height_label'] as $labelKey) {
                    $own = trim((string) ($field[$labelKey] ?? ''));
                    if ($own !== '') {
                        $clean[$labelKey] = mb_substr($own, 0, 120);
                    }
                }
                break;
            case 'color':
                $clean['colors'] = array_values(array_filter(array_map(fn ($c) => is_array($c) && trim((string) ($c['name'] ?? '')) !== '' ? [
                    'name' => mb_substr(trim((string) $c['name']), 0, 60),
                    'hex' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($c['hex'] ?? '')) ? strtolower($c['hex']) : '#ffffff',
                ] : null, (array) ($field['colors'] ?? []))));
                break;
            case 'dropdown':
                $clean['options'] = array_values(array_unique(array_filter(array_map(fn ($o) => mb_substr(trim((string) $o), 0, 120), (array) ($field['options'] ?? [])))));
                $clean['value'] = mb_substr(trim((string) ($field['value'] ?? '')), 0, 120);
                break;
            case 'number':
                $clean['value'] = is_numeric(str_replace(',', '', (string) ($field['value'] ?? ''))) ? str_replace(',', '', (string) $field['value']) : '';
                break;
            default:
                $clean['value'] = mb_substr(trim((string) ($field['value'] ?? '')), 0, $type === 'textarea' ? 5000 : 500);
        }

        return $clean;
    }

    private function fieldFilled(array $field): bool
    {
        return match ($field['type']) {
            'dimensions' => (float) $field['width'] > 0 && (float) $field['height'] > 0,
            'color' => count($field['colors']) > 0,
            default => trim((string) ($field['value'] ?? '')) !== '',
        };
    }

    public function humanSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0) . ' KB';
        }

        return $bytes . ' B';
    }

    /* ------------------------------------------------------------------ permissions */

    /**
     * Whether the customer may download / preview one deliverable right now.
     * Drafts are never visible to the customer.
     *
     * @return array{can_download: bool, can_preview: bool, reason: ?string}
     */
    public static function deliverableAccess(EcommerceOrderProof $proof, array $deliverable): array
    {
        $permission = (string) ($deliverable['permission'] ?? 'immediate');
        $status = strtolower((string) $proof->status);
        if (in_array($status, ['draft', 'pending'], true)) {
            return ['can_download' => false, 'can_preview' => false, 'reason' => 'This proof has not been sent yet.'];
        }

        return match ($permission) {
            'after_approval' => $status === 'approved'
                ? ['can_download' => true, 'can_preview' => true, 'reason' => null]
                : ['can_download' => false, 'can_preview' => true, 'reason' => 'Available after you approve this proof.'],
            // Complimentary orders have nothing to pay.
            'after_payment' => in_array(strtolower((string) $proof->order?->payment_status), ['paid', 'complimentary'], true)
                ? ['can_download' => true, 'can_preview' => true, 'reason' => null]
                : ['can_download' => false, 'can_preview' => true, 'reason' => 'Available after the order is paid in full.'],
            'preview_only' => ['can_download' => false, 'can_preview' => true, 'reason' => 'Preview only – this file cannot be downloaded.'],
            default => ['can_download' => true, 'can_preview' => true, 'reason' => null],
        };
    }
}
