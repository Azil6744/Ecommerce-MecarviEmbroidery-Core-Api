<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\ContractAmendment;
use App\Models\ContractDocument;
use App\Models\ContractMilestone;
use App\Models\ContractNote;
use App\Models\ContractPayment;
use App\Models\SiteSetting;
use App\Services\AdminFormOptions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin Contracts module (user's mockups, 2026-12-14). Admin panel only.
 * List with stat cards, Contract Details side popup (Overview, Financial, Milestones, Amendments,
 * Internal Notes, Activity Log), View Full Contract, Contract Documents, Add/Edit Contract, View Contract.
 *
 * Rules:
 * - Shown status follows the end date: an active contract past its end date becomes expired (system event).
 * - "Expiring soon" = active and ending within EXPIRING_DAYS days.
 * - An effective amendment adds its value change to the contract value and moves the end date once (`applied`).
 * - Private notes are only visible to the admin who wrote them.
 */
class AdminContractController extends Controller
{
    public const EXPIRING_DAYS = 30;

    private const FILE_RULE = 'file|max:20480|extensions:pdf,doc,docx,xls,xlsx,csv,txt,jpg,jpeg,png,webp,gif,zip';

    private const FILE_MESSAGES = [
        'file.max' => 'The file is too large. The limit is 20 MB.',
        'file.uploaded' => 'The file could not be uploaded. The limit is 20 MB.',
        'file.extensions' => 'This file type cannot be attached. Use a PDF, Office, image, text or zip file.',
    ];

    /* ================================================================ list */

    public function index(Request $request)
    {
        $this->syncExpiry();
        $today = Carbon::today();
        $soon = $today->copy()->addDays(self::EXPIRING_DAYS);
        $filter = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('search', ''));
        $perPage = max(1, min(100, (int) $request->query('per_page', 8)));
        $page = max(1, (int) $request->query('page', 1));

        $expiring = fn ($q) => $q->where('status', 'active')->whereNotNull('end_date')->whereDate('end_date', '>=', $today)->whereDate('end_date', '<=', $soon);
        $stats = [
            'total' => Contract::count(),
            'active' => Contract::where('status', 'active')->count(),
            'pending' => Contract::where('status', 'pending')->count(),
            'expiring' => $expiring(Contract::query())->count(),
            'expired' => Contract::where('status', 'expired')->count(),
            'cancelled' => Contract::where('status', 'cancelled')->count(),
        ];

        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
        $query = Contract::query()
            ->when($filter === 'expiring', $expiring)
            ->when(in_array($filter, Contract::STATUSES, true), fn ($q) => $q->where('status', $filter))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('number', $like, $term)
                ->orWhere('title', $like, $term)
                ->orWhere('contract_type', $like, $term)
                ->orWhereRaw(DB::getDriverName() === 'pgsql' ? "client::text ILIKE ?" : 'client LIKE ?', [$term])))
            ->orderByDesc('id');

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get()->map(fn (Contract $c) => $this->card($c, $today));

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
            'stats' => $stats,
        ]);
    }

    /** Dropdowns (Settings > Variables), the next contract number and the provider details of the last contract. */
    public function options(Request $request)
    {
        $keep = fn (string $type) => AdminFormOptions::names($type, $request->query($type));
        $last = Contract::query()->orderByDesc('id')->first();
        $site = SiteSetting::query()->first();
        $provider = $last?->provider ?: ['company' => $site?->site_name ?: '', 'contact' => '', 'address' => '', 'email' => '', 'phone' => ''];

        return response()->json(['success' => true, 'data' => [
            'contract_types' => AdminFormOptions::names('contract_types'),
            'payment_terms' => AdminFormOptions::names('payment_terms'),
            'payment_methods' => AdminFormOptions::names('payment_methods'),
            'billing_frequencies' => AdminFormOptions::names('contract_billing_frequencies'),
            'document_types' => AdminFormOptions::names('contract_document_types'),
            'note_types' => AdminFormOptions::names('contract_note_types'),
            'contact_methods' => AdminFormOptions::names('contract_contact_methods'),
            'milestone_icons' => ContractMilestone::ICONS,
            'statuses' => Contract::STATUSES,
            'next_number' => $this->nextNumber(),
            'provider' => $provider,
            'logo' => $this->logo(),
        ]]);
    }

    public function show(Request $request, $id)
    {
        $this->syncExpiry();

        return response()->json(['success' => true, 'data' => $this->full($this->contract($id), $request)]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $contract = DB::transaction(function () use ($data, $request) {
            $c = Contract::create($data + ['created_by' => $request->user()?->id]);
            $c->log('contract', 'created', 'Contract Created', "Contract {$c->number} created for {$c->clientName()} with a value of " . $this->money($c->value) . '.');

            return $c;
        });
        $this->notifyClient($contract, $request, 'created');

        return response()->json(['success' => true, 'message' => "Contract {$contract->number} saved.", 'data' => ['id' => $contract->id, 'number' => $contract->number]], 201);
    }

    public function update(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $this->validated($request, $contract);
        $before = $contract->replicate();
        $contract->fill($data);
        $changed = array_keys($contract->getDirty());
        $contract->save();

        if (in_array('value', $changed, true)) {
            $contract->log('contract', 'value_changed', 'Contract Updated', 'Contract value changed from ' . $this->money($before->value) . ' to ' . $this->money($contract->value) . '.');
        }
        if (in_array('status', $changed, true)) {
            $contract->log('contract', 'status_changed', 'Status Changed', 'Status changed from ' . ucfirst($before->status) . ' to ' . ucfirst($contract->status) . '.');
        }
        $other = array_diff($changed, ['value', 'status', 'updated_at']);
        if ($other) {
            $labels = array_map(fn ($f) => $this->fieldLabel($f), $other);
            $contract->log('contract', 'updated', 'Contract Updated', 'Updated ' . implode(', ', array_unique($labels)) . '.');
        }
        $this->notifyClient($contract, $request, 'updated');

        return response()->json(['success' => true, 'message' => "Contract {$contract->number} updated.", 'data' => ['id' => $contract->id, 'number' => $contract->number]]);
    }

    public function changeStatus(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $request->validate(['status' => ['required', Rule::in(Contract::STATUSES)], 'note' => 'nullable|string|max:2000']);
        if ($data['status'] === $contract->status) {
            return response()->json(['success' => false, 'message' => "This contract is already {$contract->status}."], 422);
        }
        if ($data['status'] === 'active' && $contract->end_date && $contract->end_date->lt(Carbon::today())) {
            return response()->json(['success' => false, 'message' => 'The end date has passed. Change the end date (Edit Contract) or add an amendment before making it Active.'], 422);
        }
        $old = $contract->status;
        $contract->update(['status' => $data['status']]);
        $contract->log('contract', 'status_changed', 'Status Changed', 'Status changed from ' . ucfirst($old) . ' to ' . ucfirst($data['status']) . '.' . (! empty($data['note']) ? ' ' . trim($data['note']) : ''));

        return response()->json(['success' => true, 'message' => "Contract {$contract->number} is now " . ucfirst($data['status']) . '.']);
    }

    public function duplicate(Request $request, $id)
    {
        $src = $this->contract($id)->load(['payments', 'milestones']);
        $copy = DB::transaction(function () use ($src) {
            $c = $src->replicate(['number', 'status', 'version', 'signatures', 'notify_client']);
            $c->number = $this->nextNumber();
            $c->status = 'pending';
            $c->version = 'v1.0';
            $c->signatures = null;
            $c->notify_client = false;
            $c->created_by = auth()->id();
            $c->save();
            foreach ($src->payments as $i => $p) {
                $c->payments()->create(['description' => $p->description, 'amount' => $p->amount, 'due_date' => $p->due_date, 'status' => 'pending', 'sort_order' => $i]);
            }
            foreach ($src->milestones as $i => $m) {
                $c->milestones()->create(['title' => $m->title, 'description' => $m->description, 'icon' => $m->icon, 'due_date' => $m->due_date, 'status' => 'pending', 'sort_order' => $i]);
            }
            $c->log('contract', 'created', 'Contract Created', "Duplicated from {$src->number}.");
            $src->log('contract', 'duplicated', 'Contract Duplicated', "Copied to new contract {$c->number}.");

            return $c;
        });

        return response()->json(['success' => true, 'message' => "Contract duplicated as {$copy->number}.", 'data' => ['id' => $copy->id, 'number' => $copy->number]], 201);
    }

    public function destroy($id)
    {
        $contract = $this->contract($id);
        $paths = ContractDocument::where('contract_id', $contract->id)->pluck('path')->all();
        foreach (ContractNote::where('contract_id', $contract->id)->get() as $n) {
            foreach ($n->attachments ?? [] as $a) {
                $paths[] = $a['path'] ?? null;
            }
        }
        $number = $contract->number;
        $contract->delete();
        Storage::disk('public')->delete(array_values(array_filter($paths)));

        return response()->json(['success' => true, 'message' => "Contract {$number} deleted."]);
    }

    /* ================================================================ payments */

    public function storePayment(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $this->paymentData($request);
        $data['sort_order'] = (int) $contract->payments()->max('sort_order') + 1;
        $p = $contract->payments()->create($data);
        $contract->log('payment', 'payment_scheduled', 'Payment Scheduled', "{$p->description} of " . $this->money($p->amount) . ' due ' . $this->date($p->due_date) . '.');

        return response()->json(['success' => true, 'message' => 'Payment added to the schedule.', 'warning' => $this->overScheduleWarning($contract)], 201);
    }

    public function updatePayment(Request $request, $id, $paymentId)
    {
        $contract = $this->contract($id);
        $p = $contract->payments()->whereKey($paymentId)->firstOrFail();
        $data = $this->paymentData($request);
        if ($p->status === 'paid') {
            // A paid payment keeps its amount: it is what was received.
            $data['amount'] = $p->amount;
        }
        $p->update($data);
        $contract->log('payment', 'payment_updated', 'Payment Updated', "{$p->description}: " . $this->money($p->amount) . ' due ' . $this->date($p->due_date) . '.');

        return response()->json(['success' => true, 'message' => 'Payment updated.', 'warning' => $this->overScheduleWarning($contract)]);
    }

    /** Record (mark paid) or undo a payment. */
    public function recordPayment(Request $request, $id, $paymentId)
    {
        $contract = $this->contract($id);
        $p = $contract->payments()->whereKey($paymentId)->firstOrFail();
        $data = $request->validate([
            'paid' => 'required|boolean',
            'paid_at' => 'required_if:paid,true|nullable|date|before_or_equal:today',
            'method' => 'required_if:paid,true|nullable|string|max:120',
            'reference' => 'nullable|string|max:190',
        ], ['paid_at.before_or_equal' => 'The payment date cannot be in the future.', 'paid_at.required_if' => 'Enter the date the payment was received.', 'method.required_if' => 'Choose the payment method.']);

        if ($data['paid']) {
            if ($p->status === 'paid') {
                return response()->json(['success' => false, 'message' => 'This payment is already recorded as paid.'], 422);
            }
            $p->update([
                'status' => 'paid',
                'paid_at' => $data['paid_at'],
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'transaction_id' => $p->transaction_id ?: $this->nextTransactionId(),
            ]);
            $contract->log('payment', 'payment_recorded', 'Payment Recorded', 'Payment of ' . $this->money($p->amount) . " applied to the contract ({$p->description}, {$p->method}).");

            return response()->json(['success' => true, 'message' => 'Payment of ' . $this->money($p->amount) . ' recorded.']);
        }

        if ($p->status !== 'paid') {
            return response()->json(['success' => false, 'message' => 'This payment is not paid.'], 422);
        }
        $p->update(['status' => 'pending', 'paid_at' => null, 'reference' => null]);
        $contract->log('payment', 'payment_reversed', 'Payment Reversed', "{$p->description} (" . $this->money($p->amount) . ') set back to unpaid.');

        return response()->json(['success' => true, 'message' => 'Payment set back to unpaid.']);
    }

    public function destroyPayment($id, $paymentId)
    {
        $contract = $this->contract($id);
        $p = $contract->payments()->whereKey($paymentId)->firstOrFail();
        if ($p->status === 'paid') {
            return response()->json(['success' => false, 'message' => 'A paid payment cannot be deleted. Set it back to unpaid first.'], 422);
        }
        $p->delete();
        $contract->log('payment', 'payment_removed', 'Payment Removed', "{$p->description} (" . $this->money($p->amount) . ') removed from the schedule.');

        return response()->json(['success' => true, 'message' => 'Payment removed from the schedule.']);
    }

    /** Billing frequency and accepted payment methods (Payment Details box). */
    public function updateBilling(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $request->validate([
            'billing_frequency' => 'nullable|string|max:120',
            'accepted_methods' => 'array',
            'accepted_methods.*' => 'string|max:120',
        ]);
        $contract->update(['billing_frequency' => $data['billing_frequency'] ?? null, 'accepted_methods' => array_values(array_unique($data['accepted_methods'] ?? []))]);
        $contract->log('payment', 'billing_updated', 'Payment Details Updated', 'Billing frequency and accepted payment methods updated.');

        return response()->json(['success' => true, 'message' => 'Payment details updated.']);
    }

    /* ================================================================ payment contact history */

    public function storeContact(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $request->validate([
            'contacted_on' => 'required|date|before_or_equal:today',
            'method' => 'required|string|max:120',
            'contact_person' => 'nullable|string|max:190',
            'notes' => 'required|string|max:2000',
            'next_follow_up' => 'nullable|date|after_or_equal:contacted_on',
        ], ['contacted_on.before_or_equal' => 'The contact date cannot be in the future.', 'next_follow_up.after_or_equal' => 'The follow-up date must be on or after the contact date.']);
        $data['contacted_by'] = $request->user()?->name ?: 'Admin';
        $contract->contacts()->create($data);
        $contract->log('payment', 'contact_added', 'Payment Contact Logged', "{$data['method']}: {$data['notes']}");

        return response()->json(['success' => true, 'message' => 'Contact added to the payment contact history.'], 201);
    }

    public function destroyContact($id, $contactId)
    {
        $contract = $this->contract($id);
        $contract->contacts()->whereKey($contactId)->firstOrFail()->delete();

        return response()->json(['success' => true, 'message' => 'Contact entry deleted.']);
    }

    /* ================================================================ milestones */

    public function storeMilestone(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $this->milestoneData($request);
        $data['sort_order'] = (int) $contract->milestones()->max('sort_order') + 1;
        $data['completed_at'] = $data['status'] === 'completed' ? Carbon::today()->toDateString() : null;
        $m = $contract->milestones()->create($data);
        $contract->log('milestone', 'milestone_added', 'Milestone Added', "\"{$m->title}\" added, due " . $this->date($m->due_date) . '.', false, ['milestone' => $m->title, 'update' => 'Milestone added to the schedule.']);

        return response()->json(['success' => true, 'message' => 'Milestone added.'], 201);
    }

    public function updateMilestone(Request $request, $id, $milestoneId)
    {
        $contract = $this->contract($id);
        $m = $contract->milestones()->whereKey($milestoneId)->firstOrFail();
        $data = $this->milestoneData($request);
        $update = trim((string) $request->input('update', ''));
        $oldStatus = $m->status;
        if ($data['status'] !== $oldStatus) {
            $data['completed_at'] = $data['status'] === 'completed' ? Carbon::today()->toDateString() : null;
        }
        $m->update($data);

        if ($data['status'] !== $oldStatus) {
            $label = ['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed'][$data['status']];
            $title = $data['status'] === 'completed' ? 'Milestone Completed' : 'Milestone Updated';
            $contract->log('milestone', 'milestone_' . $data['status'], $title, "\"{$m->title}\" marked as {$label}." . ($update ? " {$update}" : ''), false, ['milestone' => $m->title, 'update' => $update ?: "Status changed to {$label}."]);
        } else {
            $contract->log('milestone', 'milestone_updated', 'Milestone Updated', "\"{$m->title}\" updated." . ($update ? " {$update}" : ''), false, ['milestone' => $m->title, 'update' => $update ?: 'Milestone details updated.']);
        }

        return response()->json(['success' => true, 'message' => 'Milestone updated.']);
    }

    public function destroyMilestone($id, $milestoneId)
    {
        $contract = $this->contract($id);
        $m = $contract->milestones()->whereKey($milestoneId)->firstOrFail();
        $m->delete();
        $contract->log('milestone', 'milestone_removed', 'Milestone Removed', "\"{$m->title}\" removed from the schedule.", false, ['milestone' => $m->title, 'update' => 'Milestone removed.']);

        return response()->json(['success' => true, 'message' => 'Milestone removed.']);
    }

    /* ================================================================ amendments */

    public function storeAmendment(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $this->amendmentData($request, $contract);
        $seq = (int) $contract->amendments()->get()->map(fn ($a) => (int) preg_replace('/\D/', '', $a->number))->max() + 1;
        $a = $contract->amendments()->create($data + [
            'number' => sprintf('AMD-%03d', $seq),
            'status' => 'pending',
            'created_by' => $request->user()?->id,
            'created_by_name' => $request->user()?->name ?: 'Admin',
        ]);
        if ($request->hasFile('file')) {
            $this->saveDocument($contract, $request->file('file'), 'Amendment', $a->number, $a->id, (int) $request->input('pages') ?: null);
        }
        $contract->log('amendment', 'amendment_added', 'Amendment Added', "{$a->number} \"{$a->title}\" added as Pending.");
        if ($request->input('status') === 'effective') {
            $this->makeEffective($contract, $a);
        }

        return response()->json(['success' => true, 'message' => "Amendment {$a->number} added."], 201);
    }

    public function updateAmendment(Request $request, $id, $amendmentId)
    {
        $contract = $this->contract($id);
        $a = $contract->amendments()->whereKey($amendmentId)->firstOrFail();
        if ($a->applied) {
            return response()->json(['success' => false, 'message' => "{$a->number} is already effective and was applied to the contract. Add a new amendment to change it."], 422);
        }
        $a->update($this->amendmentData($request, $contract));
        if ($request->hasFile('file')) {
            $this->saveDocument($contract, $request->file('file'), 'Amendment', $a->number, $a->id, (int) $request->input('pages') ?: null);
        }
        $contract->log('amendment', 'amendment_updated', 'Amendment Updated', "Amendment {$a->number} updated.");

        return response()->json(['success' => true, 'message' => "Amendment {$a->number} updated."]);
    }

    public function amendmentStatus(Request $request, $id, $amendmentId)
    {
        $contract = $this->contract($id);
        $a = $contract->amendments()->whereKey($amendmentId)->firstOrFail();
        $data = $request->validate(['status' => ['required', Rule::in(ContractAmendment::STATUSES)]]);
        if ($data['status'] === $a->status) {
            return response()->json(['success' => false, 'message' => "{$a->number} is already " . ucfirst($a->status) . '.'], 422);
        }
        if ($data['status'] === 'pending' && $a->applied) {
            return response()->json(['success' => false, 'message' => "{$a->number} was already applied to the contract and cannot go back to Pending."], 422);
        }
        if ($data['status'] === 'effective') {
            $this->makeEffective($contract, $a);
        } else {
            $a->update(['status' => $data['status']]);
            $contract->log('amendment', 'amendment_' . $data['status'], 'Amendment Updated', "Amendment {$a->number} set to " . ucfirst($data['status']) . '.');
        }

        return response()->json(['success' => true, 'message' => "Amendment {$a->number} is now " . ucfirst($data['status']) . '.']);
    }

    public function destroyAmendment($id, $amendmentId)
    {
        $contract = $this->contract($id);
        $a = $contract->amendments()->whereKey($amendmentId)->firstOrFail();
        if ($a->applied) {
            return response()->json(['success' => false, 'message' => "{$a->number} was applied to the contract and cannot be deleted. Mark it as Superseded instead."], 422);
        }
        foreach ($a->documents as $d) {
            Storage::disk('public')->delete($d->path);
            $d->delete();
        }
        $a->delete();
        $contract->log('amendment', 'amendment_removed', 'Amendment Deleted', "Amendment {$a->number} deleted.");

        return response()->json(['success' => true, 'message' => "Amendment {$a->number} deleted."]);
    }

    /* ================================================================ documents */

    public function storeDocument(Request $request, $id)
    {
        $contract = $this->contract($id);
        $request->validate([
            'file' => 'required|' . self::FILE_RULE,
            'document_type' => 'nullable|string|max:60',
            'version' => 'nullable|string|max:20',
            'amendment_id' => 'nullable|integer',
            'pages' => 'nullable|integer|min:1|max:5000',
            'generated' => 'nullable|boolean',
        ], self::FILE_MESSAGES);
        $amendmentId = $request->input('amendment_id') ? $contract->amendments()->whereKey($request->input('amendment_id'))->value('id') : null;

        if ($request->boolean('generated')) {
            // The contract's own PDF: one per version, the newest is current.
            $version = $contract->version ?: 'v1.0';
            foreach ($contract->documents()->where('generated', true)->get() as $old) {
                if ($old->version === $version) {
                    Storage::disk('public')->delete($old->path);
                    $old->delete();
                } else {
                    $old->update(['is_current' => false]);
                }
            }
            $doc = $this->saveDocument($contract, $request->file('file'), 'Contract', $version, null, (int) $request->input('pages') ?: null, true, "{$contract->number}.pdf");
            $contract->log('document', 'document_generated', 'Contract Document Generated', "{$doc->name} ({$version}) generated from the contract.", true);
        } else {
            $doc = $this->saveDocument($contract, $request->file('file'), $request->input('document_type') ?: 'Other', $request->input('version') ?: null, $amendmentId, (int) $request->input('pages') ?: null);
        }

        return response()->json(['success' => true, 'message' => "{$doc->name} uploaded.", 'data' => $this->doc($doc)], 201);
    }

    public function destroyDocument($id, $documentId)
    {
        $contract = $this->contract($id);
        $d = $contract->documents()->whereKey($documentId)->firstOrFail();
        Storage::disk('public')->delete($d->path);
        $d->delete();
        if ($d->generated && $d->is_current) {
            $contract->documents()->where('generated', true)->orderByDesc('id')->first()?->update(['is_current' => true]);
        }
        $contract->log('document', 'document_removed', 'Document Deleted', "{$d->name} deleted.");

        return response()->json(['success' => true, 'message' => "{$d->name} deleted."]);
    }

    /* ================================================================ internal notes */

    public function storeNote(Request $request, $id)
    {
        $contract = $this->contract($id);
        $data = $request->validate([
            'body' => 'required|string|max:5000',
            'note_type' => 'nullable|string|max:120',
            'visibility' => 'nullable|in:team,private',
            'parent_id' => 'nullable|integer',
            'file' => 'nullable|' . self::FILE_RULE,
        ], self::FILE_MESSAGES + ['body.required' => 'Write the note first.']);

        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = $contract->notes()->whereKey($data['parent_id'])->whereNull('parent_id')->first();
            if (! $parent || ! $this->canSee($parent, $request)) {
                return response()->json(['success' => false, 'message' => 'The note you are replying to no longer exists.'], 404);
            }
        }
        $user = $request->user();
        $note = $contract->notes()->create([
            'parent_id' => $parent?->id,
            // A reply belongs to its note: same type and visibility.
            'note_type' => $parent ? $parent->note_type : ($data['note_type'] ?? 'General'),
            'visibility' => $parent ? $parent->visibility : ($data['visibility'] ?? 'team'),
            'body' => trim($data['body']),
            'user_id' => $user?->id,
            'author_name' => $user?->name ?: 'Admin',
            'attachments' => $request->hasFile('file') ? [$this->storeNoteFile($contract, $request->file('file'))] : null,
        ]);
        if ($parent) {
            $contract->log('note', 'note_reply', 'Reply Added', 'Replied to "' . Str::limit($parent->note_type ?: 'note', 60) . '": ' . Str::limit($note->body, 120));
        } elseif ($note->visibility === 'team') {
            $contract->log('note', 'note_added', 'Internal Note Added', 'Added note: ' . Str::limit($note->body, 140));
        } else {
            // Private notes stay private: the log only says one was added.
            $contract->log('note', 'note_added', 'Internal Note Added', 'A private note was added.');
        }

        return response()->json(['success' => true, 'message' => $parent ? 'Reply added.' : 'Note added.'], 201);
    }

    public function updateNote(Request $request, $id, $noteId)
    {
        $contract = $this->contract($id);
        $note = $contract->notes()->whereKey($noteId)->firstOrFail();
        if (! $this->canSee($note, $request)) {
            abort(404);
        }
        if ($note->user_id && $note->user_id !== $request->user()?->id) {
            return response()->json(['success' => false, 'message' => 'Only the admin who wrote this note can edit it.'], 403);
        }
        $data = $request->validate(['body' => 'required|string|max:5000', 'note_type' => 'nullable|string|max:120', 'visibility' => 'nullable|in:team,private']);
        $update = ['body' => trim($data['body'])];
        if (! $note->parent_id) {
            $update['note_type'] = $data['note_type'] ?? $note->note_type;
            $update['visibility'] = $data['visibility'] ?? $note->visibility;
        }
        $wasPrivate = $note->visibility === 'private';
        $note->update($update);
        if (! $note->parent_id) {
            ContractNote::where('parent_id', $note->id)->update(['visibility' => $note->visibility, 'note_type' => $note->note_type]);
        }
        if ($wasPrivate && $note->visibility === 'team') {
            $contract->log('note', 'note_shared', 'Note Shared', 'Internal note shared with team.');
        } else {
            $contract->log('note', 'note_updated', 'Internal Note Updated', $note->visibility === 'team' ? 'Updated note: ' . Str::limit($note->body, 140) : 'A private note was updated.');
        }

        return response()->json(['success' => true, 'message' => 'Note updated.']);
    }

    public function destroyNote(Request $request, $id, $noteId)
    {
        $contract = $this->contract($id);
        $note = $contract->notes()->whereKey($noteId)->firstOrFail();
        if (! $this->canSee($note, $request)) {
            abort(404);
        }
        if ($note->user_id && $note->user_id !== $request->user()?->id) {
            return response()->json(['success' => false, 'message' => 'Only the admin who wrote this note can delete it.'], 403);
        }
        $all = ContractNote::where('id', $note->id)->orWhere('parent_id', $note->id)->get();
        foreach ($all as $n) {
            Storage::disk('public')->delete(array_values(array_filter(array_column($n->attachments ?? [], 'path'))));
        }
        ContractNote::whereIn('id', $all->pluck('id'))->delete();
        $contract->log('note', 'note_removed', $note->parent_id ? 'Reply Deleted' : 'Internal Note Deleted', $note->visibility === 'team' ? 'Deleted: ' . Str::limit($note->body, 120) : 'A private note was deleted.');

        return response()->json(['success' => true, 'message' => $note->parent_id ? 'Reply deleted.' : 'Note deleted.']);
    }

    /* ================================================================ activity log */

    public function activity(Request $request, $id)
    {
        $contract = $this->contract($id);
        $category = (string) $request->query('category', 'all');
        $perPage = max(1, min(100, (int) $request->query('per_page', 6)));
        $page = max(1, (int) $request->query('page', 1));
        $q = $contract->activities()->when($category !== 'all', fn ($w) => $w->where('category', $category));
        $total = (clone $q)->count();

        return response()->json([
            'success' => true,
            'data' => $q->forPage($page, $perPage)->get()->map(fn ($a) => $this->activityRow($a)),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
            'stats' => $this->activityStats($contract),
        ]);
    }

    /* ================================================================ payloads */

    /** One card of the contract list. */
    private function card(Contract $c, Carbon $today): array
    {
        return [
            'id' => $c->id,
            'number' => $c->number,
            'status' => $c->status,
            'expiring' => $c->status === 'active' && $c->end_date && $c->end_date->gte($today) && $c->end_date->lte($today->copy()->addDays(self::EXPIRING_DAYS)),
            'client' => $c->clientName(),
            'contract_type' => $c->contract_type,
            'value' => (float) $c->value,
            'payment_terms' => $c->payment_terms,
            'start_date' => $c->start_date?->toDateString(),
            'end_date' => $c->end_date?->toDateString(),
        ];
    }

    /** Everything the side popup, the full contract, the documents page and the edit form need. */
    private function full(Contract $c, Request $request): array
    {
        $c->load(['payments', 'milestones', 'amendments.documents', 'documents', 'contacts']);
        $today = Carbon::today();

        // Payments: shown status follows the due date; the first unpaid one is "upcoming".
        $nextId = $c->payments->where('status', '!=', 'paid')->filter(fn ($p) => ! $p->due_date || $p->due_date->gte($today))->first()?->id;
        $payments = $c->payments->values()->map(fn (ContractPayment $p, $i) => [
            'id' => $p->id,
            'index' => $i + 1,
            'description' => $p->description,
            'amount' => (float) $p->amount,
            'due_date' => $p->due_date?->toDateString(),
            'status' => $p->status,
            'display_status' => $p->status === 'paid' ? 'paid' : ($p->due_date && $p->due_date->lt($today) ? 'overdue' : ($p->id === $nextId ? 'upcoming' : 'scheduled')),
            'paid_at' => $p->paid_at?->toDateString(),
            'method' => $p->method,
            'reference' => $p->reference,
            'transaction_id' => $p->transaction_id,
            'late' => $p->status === 'paid' && $p->due_date && $p->paid_at && $p->paid_at->gt($p->due_date),
        ]);

        $value = (float) $c->value;
        $paid = round((float) $c->payments->where('status', 'paid')->sum('amount'), 2);
        $overdue = $payments->where('display_status', 'overdue');
        $daysPastDue = $overdue->map(fn ($p) => Carbon::parse($p['due_date'])->diffInDays($today))->max() ?? 0;
        $latePayments = $overdue->count() + $payments->where('late', true)->count();
        $score = (int) max(0, min(100, 100 - min(50, (int) $daysPastDue) - 10 * $latePayments));
        $next = $payments->firstWhere('display_status', 'overdue') ?? $payments->firstWhere('display_status', 'upcoming');
        $count = $payments->count();
        $paidCount = $payments->where('status', 'paid')->count();

        $financial = [
            'value' => $value,
            'paid' => $paid,
            'outstanding' => round(max(0, $value - $paid), 2),
            'scheduled_total' => round((float) $c->payments->sum('amount'), 2),
            'payment_count' => $count,
            'paid_count' => $paidCount,
            'pct_count' => $count ? (int) round($paidCount / $count * 100) : 0,
            'pct_amount' => $value > 0 ? (int) min(100, round($paid / $value * 100)) : 0,
            'next_payment' => $next ? ['date' => $next['due_date'], 'amount' => $next['amount'], 'description' => $next['description']] : null,
            'delinquency' => [
                'current_due' => round((float) $overdue->sum('amount'), 2),
                'days_past_due' => (int) $daysPastDue,
                'late_payments' => $latePayments,
                'status' => $overdue->count() ? 'late' : 'on_track',
                'risk_score' => $score,
                'risk_level' => $score >= 80 ? 'low' : ($score >= 50 ? 'moderate' : 'high'),
            ],
        ];

        $milestones = $c->milestones->values()->map(fn (ContractMilestone $m) => [
            'id' => $m->id,
            'title' => $m->title,
            'description' => $m->description,
            'icon' => $m->icon,
            'due_date' => $m->due_date?->toDateString(),
            'status' => $m->status,
            'completed_at' => $m->completed_at?->toDateString(),
        ]);
        $mTotal = $milestones->count();
        $mDone = $milestones->where('status', 'completed')->count();
        $nextMilestone = $milestones->firstWhere('status', 'in_progress') ?? $milestones->firstWhere('status', 'pending');

        $amendments = $c->amendments->map(fn (ContractAmendment $a) => [
            'id' => $a->id,
            'number' => $a->number,
            'title' => $a->title,
            'description' => $a->description,
            'effective_date' => $a->effective_date?->toDateString(),
            'value_change' => (float) $a->value_change,
            'term_change' => $a->term_change,
            'new_end_date' => $a->new_end_date?->toDateString(),
            'status' => $a->status,
            'applied' => $a->applied,
            'created_by' => $a->created_by_name,
            'created_at' => $a->created_at?->toIso8601String(),
            'documents' => $a->documents->map(fn ($d) => $this->doc($d))->values(),
        ])->values();

        // Notes: private ones only for their author; replies nested under their note.
        $visible = ContractNote::where('contract_id', $c->id)->orderBy('id')->get()->filter(fn ($n) => $this->canSee($n, $request));
        $replies = $visible->whereNotNull('parent_id')->groupBy('parent_id');
        $notes = $visible->whereNull('parent_id')->sortByDesc('id')->values()->map(fn (ContractNote $n) => $this->note($n, $request) + [
            'replies' => ($replies[$n->id] ?? collect())->values()->map(fn ($r) => $this->note($r, $request)),
        ]);
        $top = $visible->whereNull('parent_id');

        $milestoneHistory = ContractActivity::where('contract_id', $c->id)->where('category', 'milestone')->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($a) => ['id' => $a->id, 'date' => $a->created_at?->toIso8601String(), 'milestone' => $a->meta['milestone'] ?? '', 'update' => $a->meta['update'] ?? $a->description, 'by' => $a->user_name]);

        return [
            'id' => $c->id,
            'number' => $c->number,
            'contract_type' => $c->contract_type,
            'title' => $c->title,
            'description' => $c->description,
            'status' => $c->status,
            'expiring' => $this->card($c, $today)['expiring'],
            'value' => $value,
            'payment_terms' => $c->payment_terms,
            'start_date' => $c->start_date?->toDateString(),
            'end_date' => $c->end_date?->toDateString(),
            'duration_days' => $c->start_date && $c->end_date ? $c->start_date->diffInDays($c->end_date) + 1 : null,
            'version' => $c->version,
            'renewal_option' => $c->renewal_option,
            'deliverables' => $c->deliverables,
            'scope_of_work' => $c->scope_of_work,
            'notes' => $c->notes,
            'billing_frequency' => $c->billing_frequency,
            'accepted_methods' => $c->accepted_methods ?? [],
            'currency' => $c->currency ?: 'USD',
            'provider' => $c->provider ?? [],
            'client' => $c->client ?? [],
            'client_name' => $c->clientName(),
            'sections' => $c->sections ?? [],
            'signatures' => $c->signatures ?? [],
            'notify_client' => $c->notify_client,
            'created_at' => $c->created_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
            'logo' => $this->logo(),
            'financial' => $financial,
            'payments' => $payments,
            'contacts' => $c->contacts->map(fn ($x) => [
                'id' => $x->id,
                'contacted_on' => $x->contacted_on?->toDateString(),
                'method' => $x->method,
                'contact_person' => $x->contact_person,
                'contacted_by' => $x->contacted_by,
                'notes' => $x->notes,
                'next_follow_up' => $x->next_follow_up?->toDateString(),
            ])->values(),
            'milestones' => $milestones,
            'milestone_stats' => [
                'total' => $mTotal,
                'completed' => $mDone,
                'in_progress' => $milestones->where('status', 'in_progress')->count(),
                'pending' => $milestones->where('status', 'pending')->count(),
                'pct' => $mTotal ? (int) round($mDone / $mTotal * 100) : 0,
            ],
            'next_milestone' => $nextMilestone,
            'milestone_history' => $milestoneHistory,
            'amendments' => $amendments,
            'amendment_stats' => [
                'total' => $amendments->count(),
                'effective' => $amendments->where('status', 'effective')->count(),
                'pending' => $amendments->where('status', 'pending')->count(),
                'superseded' => $amendments->where('status', 'superseded')->count(),
            ],
            'documents' => $c->documents->whereNull('amendment_id')->values()->map(fn ($d) => $this->doc($d)),
            'all_documents' => $c->documents->values()->map(fn ($d) => $this->doc($d)),
            'notes_list' => $notes,
            'note_stats' => [
                'total' => $top->count(),
                'team' => $top->where('visibility', 'team')->count(),
                'private' => $top->where('visibility', 'private')->count(),
                'last_updated' => $visible->max('updated_at')?->toIso8601String(),
            ],
            'activity_stats' => $this->activityStats($c),
            'recent_activity' => $c->activities()->limit(4)->get()->map(fn ($a) => $this->activityRow($a)),
        ];
    }

    private function doc(ContractDocument $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'url' => $d->url(),
            'size' => (int) $d->size,
            'mime' => $d->mime,
            'pages' => $d->pages,
            'document_type' => $d->document_type,
            'version' => $d->version,
            'is_current' => $d->is_current,
            'generated' => $d->generated,
            'amendment_id' => $d->amendment_id,
            'uploaded_by' => $d->uploaded_by_name,
            'uploaded_at' => $d->created_at?->toIso8601String(),
        ];
    }

    private function note(ContractNote $n, Request $request): array
    {
        return [
            'id' => $n->id,
            'parent_id' => $n->parent_id,
            'note_type' => $n->note_type,
            'body' => $n->body,
            'visibility' => $n->visibility,
            'author' => $n->author_name ?: 'Admin',
            'mine' => ! $n->user_id || $n->user_id === $request->user()?->id,
            'attachments' => array_map(fn ($a) => ['name' => $a['name'] ?? 'file', 'url' => '/storage/' . ltrim($a['path'] ?? '', '/'), 'size' => $a['size'] ?? 0], $n->attachments ?? []),
            'created_at' => $n->created_at?->toIso8601String(),
            'updated_at' => $n->updated_at?->toIso8601String(),
        ];
    }

    private function activityRow(ContractActivity $a): array
    {
        return [
            'id' => $a->id,
            'category' => $a->category,
            'action' => $a->action,
            'title' => $a->title,
            'description' => $a->description,
            'system' => $a->system,
            'user' => $a->user_name ?: ($a->system ? 'System' : 'Admin'),
            'at' => $a->created_at?->toIso8601String(),
        ];
    }

    private function activityStats(Contract $c): array
    {
        $q = ContractActivity::where('contract_id', $c->id);

        return [
            'total' => (clone $q)->count(),
            'user' => (clone $q)->where('system', false)->count(),
            'system' => (clone $q)->where('system', true)->count(),
            'last' => (clone $q)->max('created_at') ? Carbon::parse((clone $q)->max('created_at'))->toIso8601String() : null,
        ];
    }

    /* ================================================================ helpers */

    private function contract($id): Contract
    {
        return Contract::query()->findOrFail((int) $id);
    }

    private function canSee(ContractNote $n, Request $request): bool
    {
        return $n->visibility !== 'private' || ! $n->user_id || $n->user_id === $request->user()?->id;
    }

    /** Active contracts whose end date has passed become expired (logged once, as a system event). */
    private function syncExpiry(): void
    {
        Contract::query()->where('status', 'active')->whereNotNull('end_date')->whereDate('end_date', '<', Carbon::today())->get()
            ->each(function (Contract $c) {
                $c->update(['status' => 'expired']);
                $c->log('contract', 'expired', 'Contract Expired', 'The contract ended on ' . $this->date($c->end_date) . ' and was marked as Expired.', true);
            });
    }

    private function validated(Request $request, ?Contract $contract = null): array
    {
        $active = $request->input('status') === 'active';
        $sig = $active ? 'required' : 'nullable';
        $data = $request->validate([
            'number' => ['required', 'string', 'max:40', Rule::unique('contracts', 'number')->ignore($contract?->id)],
            'contract_type' => 'required|string|max:120',
            'value' => 'required|numeric|min:0|max:999999999',
            'payment_terms' => 'required|string|max:120',
            'provider.company' => 'required|string|max:190',
            'provider.contact' => 'required|string|max:190',
            'provider.address' => 'required|string|max:500',
            'provider.email' => 'required|email|max:190',
            'provider.phone' => 'required|string|max:40',
            'client.company' => 'required|string|max:190',
            'client.contact' => 'required|string|max:190',
            'client.address' => 'required|string|max:500',
            'client.email' => 'required|email|max:190',
            'client.phone' => 'required|string|max:40',
            'client.fax' => 'nullable|string|max:40',
            'client.website' => 'nullable|string|max:190',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'status' => ['required', Rule::in(Contract::STATUSES)],
            'version' => 'nullable|string|max:20',
            'title' => 'required|string|max:190',
            'description' => 'required|string|max:5000',
            'renewal_option' => 'nullable|boolean',
            'deliverables' => 'nullable|string|max:2000',
            'scope_of_work' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
            'sections' => 'array|max:50',
            'sections.*.title' => 'required|string|max:190',
            'sections.*.body' => 'required|string|max:10000',
            'signatures.provider.signature' => "{$sig}|string|max:190",
            'signatures.provider.name' => "{$sig}|string|max:190",
            'signatures.provider.title' => "{$sig}|string|max:190",
            'signatures.provider.date' => "{$sig}|date",
            'signatures.client.signature' => "{$sig}|string|max:190",
            'signatures.client.name' => "{$sig}|string|max:190",
            'signatures.client.title' => "{$sig}|string|max:190",
            'signatures.client.date' => "{$sig}|date",
            'notify_client' => 'nullable|boolean',
        ], [
            'number.unique' => 'This contract number is already used by another contract.',
            'end_date.after_or_equal' => 'The end date must be on or after the start date.',
            'sections.*.title.required' => 'Each paragraph needs a title.',
            'sections.*.body.required' => 'Each paragraph needs a description.',
            'signatures.*.*.required' => 'Signatures are required to make the contract Active. Save it as Pending to sign later.',
        ], [
            'provider.company' => 'company name', 'provider.contact' => 'contact name', 'provider.address' => 'address', 'provider.email' => 'email', 'provider.phone' => 'phone',
            'client.company' => 'company name', 'client.contact' => 'contact name', 'client.address' => 'address', 'client.email' => 'email', 'client.phone' => 'phone',
            'client.fax' => 'fax', 'client.website' => 'website', 'contract_type' => 'contract type', 'payment_terms' => 'payment terms', 'value' => 'contract value',
            'number' => 'contract number', 'title' => 'contract title', 'start_date' => 'start date', 'end_date' => 'end date',
        ]);
        if ($active && Carbon::parse($data['end_date'])->lt(Carbon::today())) {
            abort(response()->json(['success' => false, 'message' => 'The end date has passed, so the contract cannot be Active.', 'errors' => ['end_date' => ['The end date has passed, so the contract cannot be Active.']]], 422));
        }

        $clean = fn (array $a) => array_map(fn ($v) => is_string($v) ? trim($v) : $v, $a);

        return [
            'number' => strtoupper(trim($data['number'])),
            'contract_type' => trim($data['contract_type']),
            'value' => round((float) $data['value'], 2),
            'payment_terms' => trim($data['payment_terms']),
            'provider' => $clean($data['provider']),
            'client' => $clean($data['client']),
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'status' => $data['status'],
            'version' => trim((string) ($data['version'] ?? '')) ?: 'v1.0',
            'title' => trim($data['title']),
            'description' => trim($data['description']),
            'renewal_option' => (bool) ($data['renewal_option'] ?? false),
            'deliverables' => $data['deliverables'] ?? null,
            'scope_of_work' => $data['scope_of_work'] ?? null,
            'notes' => $data['notes'] ?? null,
            'sections' => array_values(array_map(fn ($s) => ['title' => trim($s['title']), 'body' => trim($s['body'])], $data['sections'] ?? [])),
            'signatures' => [
                'provider' => $clean($data['signatures']['provider'] ?? []),
                'client' => $clean($data['signatures']['client'] ?? []),
            ],
            'notify_client' => (bool) ($data['notify_client'] ?? false),
        ];
    }

    private function paymentData(Request $request): array
    {
        $data = $request->validate([
            'description' => 'required|string|max:190',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'due_date' => 'required|date',
            'method' => 'nullable|string|max:120',
        ], ['amount.min' => 'The amount must be more than zero.']);

        return ['description' => trim($data['description']), 'amount' => round((float) $data['amount'], 2), 'due_date' => $data['due_date'], 'method' => $data['method'] ?? null];
    }

    /** Payments scheduled for more than the contract value: allowed, but the admin is told. */
    private function overScheduleWarning(Contract $c): ?string
    {
        $sum = round((float) $c->payments()->sum('amount'), 2);
        $value = (float) $c->fresh()->value;

        return $sum > $value ? 'The payment schedule (' . $this->money($sum) . ') is more than the contract value (' . $this->money($value) . ').' : null;
    }

    private function milestoneData(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:190',
            'description' => 'nullable|string|max:500',
            'icon' => ['nullable', Rule::in(ContractMilestone::ICONS)],
            'due_date' => 'required|date',
            'status' => ['required', Rule::in(ContractMilestone::STATUSES)],
            'update' => 'nullable|string|max:500',
        ]);

        return ['title' => trim($data['title']), 'description' => $data['description'] ?? null, 'icon' => $data['icon'] ?? 'flag', 'due_date' => $data['due_date'], 'status' => $data['status']];
    }

    private function amendmentData(Request $request, Contract $contract): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:190',
            'description' => 'required|string|max:5000',
            'effective_date' => 'nullable|date',
            'value_change' => 'nullable|numeric|min:-999999999|max:999999999',
            'term_change' => 'nullable|string|max:190',
            'new_end_date' => 'nullable|date',
            'status' => 'nullable|in:pending,effective',
            'file' => 'nullable|' . self::FILE_RULE,
            'pages' => 'nullable|integer|min:1',
        ], self::FILE_MESSAGES);
        if ($request->input('status') === 'effective' && empty($data['effective_date'])) {
            abort(response()->json(['success' => false, 'message' => 'Enter the effective date.', 'errors' => ['effective_date' => ['Enter the effective date to make the amendment effective.']]], 422));
        }
        if (! empty($data['new_end_date']) && $contract->start_date && Carbon::parse($data['new_end_date'])->lt($contract->start_date)) {
            abort(response()->json(['success' => false, 'message' => 'The new end date is before the contract start date.', 'errors' => ['new_end_date' => ['The new end date must be after the contract start date (' . $this->date($contract->start_date) . ').']]], 422));
        }
        $change = round((float) ($data['value_change'] ?? 0), 2);
        if ($change < 0 && (float) $contract->value + $change < 0) {
            abort(response()->json(['success' => false, 'message' => 'The value change would make the contract value negative.', 'errors' => ['value_change' => ['The contract value is ' . $this->money($contract->value) . '; it cannot drop below zero.']]], 422));
        }

        return [
            'title' => trim($data['title']),
            'description' => trim($data['description']),
            'effective_date' => $data['effective_date'] ?? null,
            'value_change' => $change,
            'term_change' => trim((string) ($data['term_change'] ?? '')) ?: null,
            'new_end_date' => $data['new_end_date'] ?? null,
        ];
    }

    /** Applies the amendment to the contract once: value change and new end date. */
    private function makeEffective(Contract $contract, ContractAmendment $a): void
    {
        if (! $a->effective_date) {
            abort(response()->json(['success' => false, 'message' => "Set the effective date of {$a->number} first (Edit)."], 422));
        }
        DB::transaction(function () use ($contract, $a) {
            $changes = [];
            if (! $a->applied) {
                $update = [];
                if ((float) $a->value_change !== 0.0) {
                    $update['value'] = round((float) $contract->value + (float) $a->value_change, 2);
                    $changes[] = 'value changed to ' . $this->money($update['value']);
                }
                if ($a->new_end_date) {
                    $update['end_date'] = $a->new_end_date->toDateString();
                    $changes[] = 'end date moved to ' . $this->date($a->new_end_date);
                    if ($contract->status === 'expired' && $a->new_end_date->gte(Carbon::today())) {
                        $update['status'] = 'active';
                        $changes[] = 'status set back to Active';
                    }
                }
                if ($update) {
                    $contract->update($update);
                }
            }
            $a->update(['status' => 'effective', 'applied' => true]);
            $contract->log('amendment', 'amendment_effective', 'Amendment Updated', "Amendment {$a->number} updated and set to Effective." . ($changes ? ' Contract ' . implode(', ', $changes) . '.' : ''));
        });
    }

    private function saveDocument(Contract $contract, UploadedFile $file, string $type, ?string $version, ?int $amendmentId, ?int $pages, bool $generated = false, ?string $name = null): ContractDocument
    {
        $path = $file->storeAs('contract-documents/' . $contract->id, Str::uuid() . '.' . strtolower($file->getClientOriginalExtension() ?: 'pdf'), 'public');
        if (! $path) {
            abort(response()->json(['success' => false, 'message' => 'The file could not be saved. Please try again.'], 500));
        }
        $user = auth()->user();
        $doc = $contract->documents()->create([
            'amendment_id' => $amendmentId,
            'name' => $name ?: Str::limit($file->getClientOriginalName(), 180, ''),
            'path' => $path,
            'size' => $file->getSize(),
            'mime' => $file->getClientMimeType(),
            'pages' => $pages,
            'document_type' => $type,
            'version' => $version,
            'is_current' => true,
            'generated' => $generated,
            'uploaded_by' => $user?->id,
            'uploaded_by_name' => $user?->name ?: 'Admin',
        ]);
        if (! $generated) {
            $contract->log('document', 'document_uploaded', 'Document Uploaded', "{$doc->name} uploaded" . ($amendmentId ? ' to an amendment' : '') . '.');
        }

        return $doc;
    }

    private function storeNoteFile(Contract $contract, UploadedFile $file): array
    {
        $path = $file->storeAs('contract-notes/' . $contract->id, Str::uuid() . '.' . strtolower($file->getClientOriginalExtension()), 'public');

        return ['name' => Str::limit($file->getClientOriginalName(), 180, ''), 'path' => $path, 'size' => $file->getSize()];
    }

    /** Emails the client a short notice when "Notify client about this contract" is ticked. */
    private function notifyClient(Contract $c, Request $request, string $event): void
    {
        $email = $c->client['email'] ?? null;
        if (! $request->boolean('notify_client') || ! $email) {
            return;
        }
        $provider = e($c->provider['company'] ?? 'Mecarvi Embroidery');
        $name = e($c->client['contact'] ?? '');
        $html = "<p>Hello {$name},</p><p>{$provider} has " . ($event === 'created' ? 'prepared a new contract' : 'updated your contract') . ' for ' . e($c->clientName()) . '.</p>'
            . '<ul><li><b>Contract No:</b> ' . e($c->number) . '</li><li><b>Contract Type:</b> ' . e($c->contract_type) . '</li><li><b>Contract Value:</b> ' . $this->money($c->value) . '</li>'
            . '<li><b>Payment Terms:</b> ' . e($c->payment_terms) . '</li><li><b>Contract Period:</b> ' . $this->date($c->start_date) . ' – ' . $this->date($c->end_date) . '</li></ul>'
            . "<p>Please contact us if you have any questions.</p><p>{$provider}</p>";
        try {
            Mail::send([], [], fn ($m) => $m->to($email)->subject("Contract {$c->number} – {$provider}")->html($html));
            $c->log('contract', 'client_notified', 'Client Notified', "Contract notice emailed to {$email}.", true);
        } catch (\Throwable $e) {
            Log::warning('Contract client notification failed', ['contract' => $c->id, 'error' => $e->getMessage()]);
            $c->log('contract', 'client_notify_failed', 'Client Notification Failed', "The email to {$email} could not be sent.", true);
        }
    }

    private function nextNumber(): string
    {
        $max = Contract::query()->pluck('number')->map(fn ($n) => preg_match('/^CTR-\d{4}-(\d+)$/i', (string) $n, $m) ? (int) $m[1] : 0)->max() ?? 0;

        return sprintf('CTR-%s-%03d', now()->format('Y'), $max + 1);
    }

    private function nextTransactionId(): string
    {
        $max = ContractPayment::query()->whereNotNull('transaction_id')->pluck('transaction_id')->map(fn ($n) => (int) preg_replace('/\D/', '', (string) $n))->max() ?? 0;

        return sprintf('PAY-%06d', $max + 1);
    }

    private function logo(): ?string
    {
        $url = SiteSetting::query()->first()?->logo_url;
        if (! $url) {
            return null;
        }
        // Same-site path so the admin site can draw it into the generated PDF.
        $path = parse_url($url, PHP_URL_PATH);

        return $path && str_starts_with($path, '/storage/') ? $path : $url;
    }

    private function fieldLabel(string $f): string
    {
        return [
            'number' => 'contract number', 'contract_type' => 'contract type', 'payment_terms' => 'payment terms', 'provider' => 'provider information',
            'client' => 'client information', 'start_date' => 'start date', 'end_date' => 'end date', 'version' => 'version', 'title' => 'contract title',
            'description' => 'description', 'renewal_option' => 'renewal option', 'deliverables' => 'deliverables', 'scope_of_work' => 'scope of work',
            'notes' => 'notes', 'sections' => 'contract details', 'signatures' => 'signatures', 'notify_client' => 'client notification',
        ][$f] ?? str_replace('_', ' ', $f);
    }

    private function money($n): string
    {
        $n = (float) $n;

        return ($n < 0 ? '-' : '') . '$' . number_format(abs($n), 2);
    }

    private function date($d): string
    {
        return $d ? Carbon::parse($d)->format('M j, Y') : '—';
    }
}
