<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminCustomerDirectoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin Customer Management + Business Management directories.
 *
 * GET   /admin/customer-directory?audience=customer|business&search&status&verification&flag&from&to&page&per_page
 * POST  /admin/business-users                    create a business account
 * PATCH /admin/customer-directory/{id}/security  phone verification, password/recovery requirements, risk level
 */
class AdminCustomerDirectoryController extends Controller
{
    public function __construct(private AdminCustomerDirectoryService $service)
    {
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'audience' => ['nullable', 'in:customer,business'],
            'search' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', 'in:all,active,deactivated,banned'],
            'verification' => ['nullable', 'in:all,verified,unverified,email_unverified,phone_unverified'],
            'flag' => ['nullable', 'in:' . implode(',', AdminCustomerDirectoryService::FLAGS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->directory($data),
        ]);
    }

    public function storeBusiness(Request $request)
    {
        try {
            $data = $request->validate([
                'business_name' => ['required', 'string', 'max:255'],
                'owner_name' => ['nullable', 'string', 'max:255'],
                'authorized_person_name' => ['nullable', 'string', 'max:255'],
                'name' => ['nullable', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'username' => ['nullable', 'string', 'max:100', 'unique:users,username'],
                'phone' => ['nullable', 'string', 'max:100'],
                'address' => ['nullable', 'string', 'max:500'],
                'job_title' => ['nullable', 'string', 'max:100'],
                'business_type' => ['nullable', 'string', 'max:100'],
                'business_website' => ['nullable', 'string', 'max:255'],
                'fax_number' => ['nullable', 'string', 'max:100'],
                'tax_id' => ['nullable', 'string', 'max:100'],
                'tax_exemption_status' => ['nullable', 'string', 'max:100'],
                'payment_terms' => ['nullable', 'string', 'max:100'],
                'credit_limit' => ['nullable', 'string', 'max:100'],
                'avatar' => ['nullable', 'string'],
                'password' => ['nullable', 'string', 'min:8'],
                'email_verified' => ['sometimes', 'boolean'],
                'send_email_details' => ['sometimes', 'boolean'],
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $e->errors()], 422);
        }

        $ownerName = $data['owner_name'] ?? $data['authorized_person_name'] ?? $data['name'] ?? $data['business_name'];
        $rawPassword = !empty($data['password']) ? $data['password'] : Str::random(24);

        $user = User::create([
            'name' => $ownerName,
            'email' => $data['email'],
            'username' => !empty($data['username']) ? $data['username'] : null,
            'phone' => !empty($data['phone']) ? $data['phone'] : null,
            'address' => !empty($data['address']) ? $data['address'] : null,
            'business_name' => $data['business_name'],
            'business_type' => !empty($data['business_type']) ? $data['business_type'] : null,
            'business_website' => !empty($data['business_website']) ? $data['business_website'] : null,
            'fax_number' => !empty($data['fax_number']) ? $data['fax_number'] : null,
            'job_title' => !empty($data['job_title']) ? $data['job_title'] : 'Owner',
            'tax_id' => !empty($data['tax_id']) ? $data['tax_id'] : null,
            'tax_exemption_status' => !empty($data['tax_exemption_status']) ? $data['tax_exemption_status'] : null,
            'payment_terms' => !empty($data['payment_terms']) ? $data['payment_terms'] : null,
            'credit_limit' => !empty($data['credit_limit']) ? $data['credit_limit'] : null,
            'avatar' => !empty($data['avatar']) ? $data['avatar'] : null,
            'role' => 'business',
            'password' => Hash::make($rawPassword),
            'email_verified_at' => !empty($data['email_verified']) ? Carbon::now() : null,
            // No password was shared with the owner, so they must set one on first sign-in.
            'password_update_required_at' => empty($data['password']) ? Carbon::now() : null,
        ]);

        try {
            $user->assignRole('business');
        } catch (\Throwable $e) {
            // Spatie role may not exist in older local databases; the role column still marks the account.
        }

        if (!empty($data['send_email_details'])) {
            try {
                $body = "Hello {$ownerName},\n\n"
                    . "Your business account for {$data['business_name']} has been created.\n\n"
                    . "Email: {$data['email']}\n"
                    . (!empty($data['username']) ? "Username: {$data['username']}\n" : "")
                    . (!empty($data['password']) ? "Temporary Password: {$data['password']}\n" : "")
                    . "\nPlease sign in and update your security settings as needed.\n";

                Mail::raw($body, function ($message) use ($data) {
                    $message->to($data['email'])
                        ->subject("Welcome to Mecarvi - Your Business Account Details");
                });
            } catch (\Throwable $e) {
                Log::warning('Failed to send business user welcome email', [
                    'user_id' => $user->id,
                    'email' => $data['email'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Business created successfully.',
            'data' => ['id' => $user->id],
        ], 201);
    }

    public function updateSecurity(Request $request, $id)
    {
        $data = $request->validate([
            'phone_verified' => ['sometimes', 'boolean'],
            'password_update_required' => ['sometimes', 'boolean'],
            'account_recovery_required' => ['sometimes', 'boolean'],
            'risk_level' => ['sometimes', 'nullable', 'in:low,medium,high'],
            'risk_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = User::find($id);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Account not found.'], 404);
        }

        $map = [
            'phone_verified' => 'phone_verified_at',
            'password_update_required' => 'password_update_required_at',
            'account_recovery_required' => 'account_recovery_required_at',
        ];
        foreach ($map as $input => $column) {
            if (array_key_exists($input, $data)) {
                $user->{$column} = $data[$input] ? ($user->{$column} ?: Carbon::now()) : null;
            }
        }
        if (array_key_exists('risk_level', $data)) {
            $user->risk_level = $data['risk_level'];
        }
        if (array_key_exists('risk_reason', $data)) {
            $user->risk_reason = $data['risk_reason'];
        }
        $user->save();

        return response()->json(['success' => true, 'message' => 'Account security updated.']);
    }
}
