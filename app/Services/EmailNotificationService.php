<?php

namespace App\Services;

use App\Models\EcommerceDispute;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderProof;
use App\Models\EcommerceOrderVerification;
use App\Models\EmailNotificationLog;
use App\Models\EmailNotificationSetting;
use App\Models\EmailTemplate;
use App\Support\EmailCatalog;
use App\Support\EmailDesignData;
use App\Support\EmailDesigns;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class EmailNotificationService
{
    private const MEMBERSHIP_UPDATE_VARIABLES = ['customer_name', 'customer_email', 'membership_plan', 'previous_plan', 'new_plan', 'effective_date', 'amount', 'update_title', 'update_message', 'site_name'];

    public const EVENTS = [
        'approved_qoute' => [
            'label' => 'Approved Quote',
            'category' => 'sales',
            'subject' => 'Approved Qoute',
            'heading' => 'Your Quote Has Been Approved',
            'body_text' => "Hi {{customer_name}},\n\nGreat news! Your quote request {{quote_number}} has been approved.\n\nTotal Amount: {{total_amount}}",
            'variables' => ['customer_name', 'customer_email', 'quote_number', 'total_amount', 'site_name'],
        ],
        'quote_ready' => [
            'label' => 'Quote Ready',
            'category' => 'sales',
            'subject' => 'Your quote {{quote_number}} is ready',
            'heading' => 'Your Quote Is Ready',
            'body_text' => "Hi {{customer_name}},\n\nYour quote {{quote_number}} is ready for review.\n\nQuoted Amount: {{total_amount}}",
            'variables' => ['customer_name', 'customer_email', 'quote_number', 'total_amount', 'site_name'],
        ],
        'quote_revision_requested' => [
            'label' => 'Quote Revision Requested',
            'category' => 'sales',
            'subject' => 'Revision Requested For Quote {{quote_number}}',
            'heading' => 'Quote Revision Requested',
            'body_text' => "Hi {{customer_name}},\n\nWe have received your revision request for quote {{quote_number}}:\n\n\"{{revision_notes}}\"\n\nOur team is reviewing your requested adjustments and will provide an updated quote shortly.",
            'variables' => ['customer_name', 'customer_email', 'quote_number', 'revision_notes', 'site_name'],
        ],
        'bank_credit_supplier' => [
            'label' => 'Bank Credit Supplier',
            'category' => 'financial',
            'subject' => 'Bank Credit Supplier',
            'heading' => 'Bank Credit Supplier Advice',
            'body_text' => "Hi {{supplier_name}},\n\nA bank credit of {{amount}} has been processed under reference {{reference_number}}.",
            'variables' => ['supplier_name', 'amount', 'reference_number', 'site_name'],
        ],
        'customer_membership_salary_change_pending_approval' => [
            'label' => 'Membership Salary Change Pending Approval',
            'category' => 'membership',
            'subject' => 'Pending Approval',
            'heading' => 'Membership Change Pending Approval',
            'body_text' => "Hi {{customer_name}},\n\nYour membership salary change request for {{membership_plan}} is pending approval.",
            'variables' => ['customer_name', 'customer_email', 'membership_plan', 'status', 'site_name'],
        ],
        'customer_credit_verification' => [
            'label' => 'Customer Credit Verification',
            'category' => 'security',
            'subject' => 'Verification Required',
            'heading' => 'Credit Verification Required',
            'body_text' => "Hi {{customer_name}},\n\nPlease enter the verification code {{verification_code}} to complete your credit verification.",
            'variables' => ['customer_name', 'customer_email', 'verification_code', 'site_name'],
        ],
        'customer_credit_requested' => [
            'label' => 'Customer Credit Requested',
            'category' => 'financial',
            'subject' => 'Credit Verification Requested',
            'heading' => 'Credit Request Submitted',
            'body_text' => "Hi {{customer_name}},\n\nYour credit request for {{amount}} has been received and is being processed.",
            'variables' => ['customer_name', 'customer_email', 'amount', 'site_name'],
        ],
        'customer_referral_commission' => [
            'label' => 'Customer Referral Commission',
            'category' => 'rewards',
            'subject' => "Congrats! You've earned commission for referral",
            'heading' => 'Referral Commission Earned',
            'body_text' => "Hi {{customer_name}},\n\nCongratulations! You have earned {{commission_amount}} in referral commission using code {{referral_code}}.",
            'variables' => ['customer_name', 'customer_email', 'commission_amount', 'referral_code', 'site_name'],
        ],
        'customer_add_balance' => [
            'label' => 'Customer Add Balance',
            'category' => 'wallet',
            'subject' => 'Congrats! We have added balance to your wallet',
            'heading' => 'Wallet Balance Added',
            'body_text' => "Hi {{customer_name}},\n\nWe have credited {{amount}} to your wallet. Your new balance is {{new_balance}}.",
            'variables' => ['customer_name', 'customer_email', 'amount', 'new_balance', 'site_name'],
        ],
        'customer_sub_balance' => [
            'label' => 'Customer Subtract Balance',
            'category' => 'wallet',
            'subject' => 'Congrats! We have deducted balance from your wallet',
            'heading' => 'Wallet Balance Adjusted',
            'body_text' => "Hi {{customer_name}},\n\nAn amount of {{amount}} has been deducted from your wallet. Your updated balance is {{new_balance}}.",
            'variables' => ['customer_name', 'customer_email', 'amount', 'new_balance', 'site_name'],
        ],
        'protection_plan_admin_reject' => [
            'label' => 'Protection Plan Admin Reject',
            'category' => 'protection',
            'subject' => 'Protection Plan Admin Reject',
            'heading' => 'Protection Plan Request Declined',
            'body_text' => "Hi {{customer_name}},\n\nYour request for {{plan_name}} was not approved. Reason: {{reason}}.",
            'variables' => ['customer_name', 'customer_email', 'plan_name', 'reason', 'site_name'],
        ],
        'protection_plan_admin_accept' => [
            'label' => 'Protection Plan Admin Accept',
            'category' => 'protection',
            'subject' => 'Protection Plan Admin Accept',
            'heading' => 'Protection Plan Approved',
            'body_text' => "Hi {{customer_name}},\n\nYour protection plan {{plan_name}} has been accepted and activated.",
            'variables' => ['customer_name', 'customer_email', 'plan_name', 'site_name'],
        ],
        'protection_plan_claim_amount' => [
            'label' => 'Protection Plan Claim Amount',
            'category' => 'protection',
            'subject' => 'Approved Amount Claimed For Protection Plan',
            'heading' => 'Protection Plan Claim Amount Approved',
            'body_text' => "Hi {{customer_name}},\n\nYour claim {{claim_id}} has been approved for the amount of {{amount}}.",
            'variables' => ['customer_name', 'customer_email', 'claim_id', 'amount', 'site_name'],
        ],
        'protection_plan_claim_approved' => [
            'label' => 'Protection Plan Claim Approved',
            'category' => 'protection',
            'subject' => 'Protection Plan Claim Has Been Approved',
            'heading' => 'Claim Approved',
            'body_text' => "Hi {{customer_name}},\n\nYour protection plan claim {{claim_id}} has been approved.",
            'variables' => ['customer_name', 'customer_email', 'claim_id', 'site_name'],
        ],
        'protection_plan_claim_submitted' => [
            'label' => 'Protection Plan Claim Submitted',
            'category' => 'protection',
            'subject' => 'Protection Plan Claim Submitted',
            'heading' => 'Claim Received',
            'body_text' => "Hi {{customer_name}},\n\nWe received your protection plan claim {{claim_id}}. Our team is reviewing the details.",
            'variables' => ['customer_name', 'customer_email', 'claim_id', 'site_name'],
        ],
        'customer_loan_disburse' => [
            'label' => 'Customer Loan Disburse',
            'category' => 'financial',
            'subject' => 'How About You Consult In Tool Successfully',
            'heading' => 'Loan Disbursed Successfully',
            'body_text' => "Hi {{customer_name}},\n\nYour loan disbursement {{disbursement_id}} of {{amount}} has been completed successfully.",
            'variables' => ['customer_name', 'customer_email', 'amount', 'disbursement_id', 'site_name'],
        ],
        'customer_artisan_commission_withdraw_approved' => [
            'label' => 'Artisan Commission Withdraw Approved',
            'category' => 'financial',
            'subject' => 'How About You Consult In Tool Approved',
            'heading' => 'Withdrawal Approved',
            'body_text' => "Hi {{artisan_name}},\n\nYour commission withdrawal request for {{amount}} has been approved.",
            'variables' => ['artisan_name', 'amount', 'site_name'],
        ],
        'customer_artisan_withdraw_request_cancelled' => [
            'label' => 'Artisan Withdraw Request Cancelled',
            'category' => 'financial',
            'subject' => 'Artisan Request Cancelled',
            'heading' => 'Withdrawal Request Cancelled',
            'body_text' => "Hi {{artisan_name}},\n\nYour withdrawal request {{request_id}} has been cancelled. Reason: {{reason}}.",
            'variables' => ['artisan_name', 'request_id', 'reason', 'site_name'],
        ],
        'customer_artisan_withdraw_request' => [
            'label' => 'Artisan Withdraw Request',
            'category' => 'financial',
            'subject' => 'Artisan Request',
            'heading' => 'Withdrawal Request Received',
            'body_text' => "Hi {{artisan_name}},\n\nYour withdrawal request {{request_id}} for {{amount}} has been received and is under review.",
            'variables' => ['artisan_name', 'request_id', 'amount', 'site_name'],
        ],
        'message_sent' => [
            'label' => 'Message Sent',
            'category' => 'messaging',
            'subject' => 'New Message Sent',
            'heading' => 'Message Delivered',
            'body_text' => "Hi {{recipient_name}},\n\nYou sent a message to {{sender_name}}: \"{{message_preview}}\".",
            'variables' => ['recipient_name', 'sender_name', 'message_preview', 'site_name'],
        ],
        'message_from_customer' => [
            'label' => 'Message From Customer',
            'category' => 'messaging',
            'subject' => "You've Received New Message From Customer",
            'heading' => 'New Customer Message',
            'body_text' => "You received a new message from {{customer_name}}:\n\n\"{{message_preview}}\"",
            'variables' => ['customer_name', 'message_preview', 'site_name'],
        ],
        'customer_cancellation' => [
            'label' => 'Notice Of Order Cancellation',
            'category' => 'orders',
            'subject' => 'Notice Of Order Cancellation',
            'heading' => 'Order Cancelled',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has been cancelled. Reason: {{reason}}",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'reason', 'site_name'],
        ],
        'customer_product_question' => [
            'label' => 'Customer Product Question Answered',
            'category' => 'support',
            'subject' => 'Your Question Has Been Answered',
            'heading' => 'Product Question Answered',
            'body_text' => "Hi {{customer_name}},\n\nYour question about {{product_name}} has been answered:\n\nQ: {{question}}\nA: {{answer}}",
            'variables' => ['customer_name', 'product_name', 'question', 'answer', 'site_name'],
        ],
        'customer_product_question_reply' => [
            'label' => 'Customer Product Question Reply',
            'category' => 'support',
            'subject' => 'Customer Question Reply',
            'heading' => 'Reply to Product Question',
            'body_text' => "Hi {{customer_name}},\n\nThere is a reply to the question on {{product_name}}:\n\n\"{{reply}}\"",
            'variables' => ['customer_name', 'product_name', 'question', 'reply', 'site_name'],
        ],
        'customer_qoute_request' => [
            'label' => 'Customer Quote Request',
            'category' => 'sales',
            'subject' => 'Notice! There Is A New Quote Request',
            'heading' => 'New Quote Request Received',
            'body_text' => "Notice: A new quote request {{quote_number}} has been submitted by {{customer_name}}.",
            'variables' => ['customer_name', 'customer_email', 'quote_number', 'site_name'],
        ],
        'customer_pay_out' => [
            'label' => 'Customer Payout Approved',
            'category' => 'financial',
            'subject' => 'Great news! Payout Request Approved',
            'heading' => 'Payout Approved',
            'body_text' => "Hi {{customer_name}},\n\nGreat news! Your payout request {{payout_id}} for {{amount}} has been approved.",
            'variables' => ['customer_name', 'customer_email', 'payout_id', 'amount', 'site_name'],
        ],
        'customer_refund' => [
            'label' => 'Customer Refund Approved',
            'category' => 'financial',
            'subject' => 'Great news! Your Refund Is Approved',
            'heading' => 'Refund Approved',
            'body_text' => "Hi {{customer_name}},\n\nYour refund request for order {{order_number}} in the amount of {{amount}} has been approved.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'amount', 'site_name'],
        ],
        'customer_due_soon' => [
            'label' => 'Customer Account Due Soon',
            'category' => 'billing',
            'subject' => 'Notice! Your Account Due Date Notice',
            'heading' => 'Payment Due Soon',
            'body_text' => "Hi {{customer_name}},\n\nThis is a friendly reminder that your account payment of {{amount_due}} is due on {{due_date}}.",
            'variables' => ['customer_name', 'due_date', 'amount_due', 'site_name'],
        ],
        'customer_membership_expire' => [
            'label' => 'Customer Membership Expiring Soon',
            'category' => 'membership',
            'subject' => 'Notice! Your Membership Expired Soon',
            'heading' => 'Membership Expiring Soon',
            'body_text' => "Hi {{customer_name}},\n\nYour {{membership_plan}} membership will expire on {{expiry_date}}. Please renew to retain your benefits.",
            'variables' => ['customer_name', 'membership_plan', 'expiry_date', 'site_name'],
        ],
        'customer_membership_renewal_reminder' => [
            'label' => 'Customer Membership Renewal Reminder',
            'category' => 'membership',
            'subject' => 'Your Membership Renews Soon',
            'heading' => 'Upcoming Renewal',
            'body_text' => "Hi {{customer_name}},

Your {{membership_plan}} membership renews on {{renewal_date}} for {{renewal_amount}}. No action is needed. To make changes, visit your membership page before that date.",
            'variables' => ['customer_name', 'membership_plan', 'renewal_date', 'renewal_amount', 'site_name'],
        ],
        'customer_membership_payment_failed' => [
            'label' => 'Customer Membership Payment Failed',
            'category' => 'membership',
            'subject' => 'Action Needed: Membership Payment Failed',
            'heading' => 'Payment Failed',
            'body_text' => "Hi {{customer_name}},

We could not collect {{amount_due}} for your {{membership_plan}} membership. {{grace_notice}} Please add funds or update your payment method.",
            'variables' => ['customer_name', 'membership_plan', 'amount_due', 'grace_notice', 'site_name'],
        ],
        'loyalty_point_redemption' => [
            'label' => 'Loyalty Point Redemption',
            'category' => 'rewards',
            'subject' => 'Loyalty Points Redeemed Successfully',
            'heading' => 'Loyalty Points Redeemed',
            'body_text' => "Hi {{customer_name}},\n\nYou have successfully redeemed {{points_redeemed}} points for {{reward_description}}.",
            'variables' => ['customer_name', 'points_redeemed', 'reward_description', 'site_name'],
        ],
        'loyalty_points_earned' => [
            'label' => 'Loyalty Points Earned',
            'category' => 'rewards',
            'subject' => 'You earned {{points_earned}} reward points',
            'heading' => 'Points Earned',
            'body_text' => "Hi {{customer_name}},\n\nGreat news! You earned {{points_earned}} points ({{reward_reference}}). Your available balance is now {{points_balance}} points.",
            'variables' => ['customer_name', 'points_earned', 'reward_reference', 'points_balance', 'site_name'],
        ],
        'loyalty_points_expiring' => [
            'label' => 'Loyalty Points Expiring',
            'category' => 'rewards',
            'subject' => 'Your reward points are about to expire',
            'heading' => 'Points Expiring Soon',
            'body_text' => "Hi {{customer_name}},\n\n{{points_expiring}} of your reward points (worth \${{dollar_value}}) expire on {{expiry_date}}. Use them on your next order before they are gone.",
            'variables' => ['customer_name', 'points_expiring', 'expiry_date', 'dollar_value', 'site_name'],
        ],
        'loyalty_points_expired' => [
            'label' => 'Loyalty Points Expired',
            'category' => 'rewards',
            'subject' => 'Some of your reward points have expired',
            'heading' => 'Points Expired',
            'body_text' => "Hi {{customer_name}},\n\n{{points_expired}} reward points have expired. Your available balance is now {{points_balance}} points.",
            'variables' => ['customer_name', 'points_expired', 'points_balance', 'site_name'],
        ],
        'loyalty_points_adjusted' => [
            'label' => 'Loyalty Points Adjusted',
            'category' => 'rewards',
            'subject' => 'Your reward points were adjusted',
            'heading' => 'Points Adjustment',
            'body_text' => "Hi {{customer_name}},\n\nYour reward points were adjusted by {{points_change}}. Reason: {{reason}}. Your available balance is now {{points_balance}} points.",
            'variables' => ['customer_name', 'points_change', 'reason', 'points_balance', 'site_name'],
        ],
        'loyalty_tier_upgraded' => [
            'label' => 'Loyalty Tier Upgrade',
            'category' => 'rewards',
            'subject' => 'You reached {{tier_name}} tier!',
            'heading' => 'Tier Upgrade',
            'body_text' => "Hi {{customer_name}},\n\nCongratulations! You moved up from {{previous_tier}} to {{tier_name}}. Enjoy your new benefits.",
            'variables' => ['customer_name', 'tier_name', 'previous_tier', 'site_name'],
        ],
        'referral_product_commission' => [
            'label' => 'Referral Product Commission',
            'category' => 'rewards',
            'subject' => "Thank You! You've Earned Commission",
            'heading' => 'Commission Earned',
            'body_text' => "Hi {{customer_name}},\n\nThank you! You earned {{commission_amount}} in commission on {{product_name}}.",
            'variables' => ['customer_name', 'product_name', 'commission_amount', 'site_name'],
        ],
        'change_email_confirmation' => [
            'label' => 'Change Email Confirmation',
            'category' => 'system',
            'subject' => "You've Successfully Changed Your Email",
            'heading' => 'Email Changed Successfully',
            'body_text' => "Hi {{customer_name}},\n\nYour account email address has been updated to {{new_email}}.",
            'variables' => ['customer_name', 'new_email', 'site_name'],
        ],
        'change_password_confirmation' => [
            'label' => 'Change Password Confirmation',
            'category' => 'system',
            'subject' => "You've Successfully Changed Your Password",
            'heading' => 'Password Changed Successfully',
            'body_text' => "Hi {{customer_name}},\n\nYour account password was updated successfully. If you did not perform this action, please contact support immediately.",
            'variables' => ['customer_name', 'site_name'],
        ],
        'customer_order_cancellation' => [
            'label' => 'Customer Order Cancellation',
            'category' => 'orders',
            'subject' => 'Order Cancelled',
            'heading' => 'Order Cancelled',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has been cancelled.",
            'variables' => ['customer_name', 'order_number', 'reason', 'site_name'],
        ],
        'forgot_password' => [
            'label' => 'Forgot Password',
            'category' => 'system',
            'subject' => 'Reset Your Password',
            'heading' => 'Password Reset Request',
            'body_text' => "Hi {{customer_name}},\n\nWe received a password reset request. Click below to set a new password.",
            'button_text' => 'Reset Password',
            'button_url' => '{{reset_link}}',
            'variables' => ['customer_name', 'customer_email', 'reset_link', 'expiry_minutes', 'site_name'],
        ],
        'order_delivered' => [
            'label' => 'Order Delivered',
            'category' => 'orders',
            'subject' => 'Great News! Your Order Has Been Delivered',
            'heading' => 'Order Delivered',
            'body_text' => "Hi {{customer_name}},\n\nGreat news! Your order {{order_number}} has been delivered successfully.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'order_total', 'site_name'],
        ],
        'order_delayed' => [
            'label' => 'Order Delayed',
            'category' => 'orders',
            'subject' => 'Your Order Is Being Delayed',
            'heading' => 'Order Shipment Delay',
            'body_text' => "Hi {{customer_name}},\n\nWe are sorry to inform you that your order {{order_number}} is experiencing a slight delay. Reason: {{delay_reason}}",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'delay_reason', 'site_name'],
        ],
        'order_declined' => [
            'label' => 'Order Declined',
            'category' => 'orders',
            'subject' => "We're Sorry, Your Order Has Been Declined",
            'heading' => 'Order Declined',
            'body_text' => "Hi {{customer_name}},\n\nWe regret to inform you that your order {{order_number}} was declined. Reason: {{reason}}",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'reason', 'site_name'],
        ],
        'order_verification' => [
            'label' => 'Order Verification',
            'category' => 'orders',
            'subject' => 'Your Order Is Pending Verification',
            'heading' => 'Order Pending Verification',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} is currently pending identity or payment verification.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'site_name'],
        ],
        'order_processing' => [
            'label' => 'Order Processing',
            'category' => 'orders',
            'subject' => 'Great News! Your Order Is Processing',
            'heading' => 'Order Is Processing',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} is currently being processed by our production team.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'site_name'],
        ],
        'order_out_for_delivery' => [
            'label' => 'Order Out For Delivery',
            'category' => 'orders',
            'subject' => 'Your Order Is Out For Delivery',
            'heading' => 'Out For Delivery',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} is out for delivery and will arrive soon!",
            'button_text' => 'Track Package',
            'button_url' => '{{tracking_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'tracking_url', 'site_name'],
        ],
        'order_verification_expired' => [
            'label' => 'Order Verification Deadline Passed',
            'category' => 'orders',
            'subject' => 'Verification deadline passed - {{order_number}}',
            'heading' => 'Verification Deadline Passed',
            'body_text' => "Hi {{customer_name}},\n\nWe did not receive the documents for order {{order_number}} by {{deadline_date}}. Your order stays on hold. Please contact us so we can help.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'deadline_date', 'site_name'],
        ],
        // Returns and refund claims: one template per step.
        'customer_return_submitted' => [
            'label' => 'Return / Refund: Request Received',
            'category' => 'orders',
            'subject' => 'Request Received - {{return_number}}',
            'heading' => 'Request Received',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_under_review' => [
            'label' => 'Return / Refund: Request Under Review',
            'category' => 'orders',
            'subject' => 'Request Under Review - {{return_number}}',
            'heading' => 'Request Under Review',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_investigation' => [
            'label' => 'Return / Refund: Claim Under Investigation',
            'category' => 'orders',
            'subject' => 'Claim Under Investigation - {{return_number}}',
            'heading' => 'Claim Under Investigation',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_approved' => [
            'label' => 'Return / Refund: Return Approved',
            'category' => 'orders',
            'subject' => 'Return Approved - {{return_number}}',
            'heading' => 'Return Approved',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_declined' => [
            'label' => 'Return / Refund: Request Declined',
            'category' => 'orders',
            'subject' => 'Request Declined - {{return_number}}',
            'heading' => 'Request Declined',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_more_info' => [
            'label' => 'Return / Refund: More Information Needed',
            'category' => 'orders',
            'subject' => 'More Information Needed - {{return_number}}',
            'heading' => 'More Information Needed',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_item_returned' => [
            'label' => 'Return / Refund: Return Shipment Recorded',
            'category' => 'orders',
            'subject' => 'Return Shipment Recorded - {{return_number}}',
            'heading' => 'Return Shipment Recorded',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_item_received' => [
            'label' => 'Return / Refund: Returned Item Received',
            'category' => 'orders',
            'subject' => 'Returned Item Received - {{return_number}}',
            'heading' => 'Returned Item Received',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_inspected' => [
            'label' => 'Return / Refund: Returned Item Inspected',
            'category' => 'orders',
            'subject' => 'Returned Item Inspected - {{return_number}}',
            'heading' => 'Returned Item Inspected',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_refunded' => [
            'label' => 'Return / Refund: Refund Issued',
            'category' => 'orders',
            'subject' => 'Refund Issued - {{return_number}}',
            'heading' => 'Refund Issued',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_resolved' => [
            'label' => 'Return / Refund: Return Resolved',
            'category' => 'orders',
            'subject' => 'Return Resolved - {{return_number}}',
            'heading' => 'Return Resolved',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_completed' => [
            'label' => 'Return / Refund: Request Completed',
            'category' => 'orders',
            'subject' => 'Request Completed - {{return_number}}',
            'heading' => 'Request Completed',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        'customer_return_cancelled' => [
            'label' => 'Return / Refund: Request Cancelled',
            'category' => 'orders',
            'subject' => 'Request Cancelled - {{return_number}}',
            'heading' => 'Request Cancelled',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\n{{request_type}}: {{return_number}}\nOrder: {{order_number}}",
            'button_text' => 'View Request',
            'button_url' => '{{return_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'return_number', 'request_type', 'message', 'return_url', 'site_name'],
        ],
        // Order replacements: one template per status change or admin action.
        'customer_replacement_submitted' => [
            'label' => 'Replacement Request Submitted',
            'category' => 'orders',
            'subject' => 'Replacement Request Submitted - {{request_number}}',
            'heading' => 'We received your replacement request',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_under_review' => [
            'label' => 'Replacement Under Review',
            'category' => 'orders',
            'subject' => 'Replacement Under Review - {{request_number}}',
            'heading' => 'Your replacement is under review',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_awaiting_customer_response' => [
            'label' => 'Replacement: More Details Needed',
            'category' => 'orders',
            'subject' => 'Replacement: More Details Needed - {{request_number}}',
            'heading' => 'Action needed on your replacement request',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_awaiting_product_return' => [
            'label' => 'Replacement: Return Required',
            'category' => 'orders',
            'subject' => 'Replacement: Return Required - {{request_number}}',
            'heading' => 'Please return the original item',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_return_tracking_received' => [
            'label' => 'Replacement: Return Tracking Received',
            'category' => 'orders',
            'subject' => 'Replacement: Return Tracking Received - {{request_number}}',
            'heading' => 'We received your return tracking',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_return_received' => [
            'label' => 'Replacement: Returned Item Received',
            'category' => 'orders',
            'subject' => 'Replacement: Returned Item Received - {{request_number}}',
            'heading' => 'We received your returned item',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_escalated' => [
            'label' => 'Replacement Escalated',
            'category' => 'orders',
            'subject' => 'Replacement Escalated - {{request_number}}',
            'heading' => 'Your replacement request was escalated',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_approved' => [
            'label' => 'Replacement Approved',
            'category' => 'orders',
            'subject' => 'Replacement Approved - {{request_number}}',
            'heading' => 'Your replacement was approved',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_partially_approved' => [
            'label' => 'Replacement Partially Approved',
            'category' => 'orders',
            'subject' => 'Replacement Partially Approved - {{request_number}}',
            'heading' => 'Your replacement was partially approved',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_declined' => [
            'label' => 'Replacement Declined',
            'category' => 'orders',
            'subject' => 'Replacement Declined - {{request_number}}',
            'heading' => 'Update on your replacement request',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_withdrawn' => [
            'label' => 'Replacement Withdrawn',
            'category' => 'orders',
            'subject' => 'Replacement Withdrawn - {{request_number}}',
            'heading' => 'Your replacement request was withdrawn',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_expired' => [
            'label' => 'Replacement Expired',
            'category' => 'orders',
            'subject' => 'Replacement Expired - {{request_number}}',
            'heading' => 'Your replacement request has expired',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_in_production' => [
            'label' => 'Replacement In Production',
            'category' => 'orders',
            'subject' => 'Replacement In Production - {{request_number}}',
            'heading' => 'Your replacement is in production',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_processing' => [
            'label' => 'Replacement Processing',
            'category' => 'orders',
            'subject' => 'Replacement Processing - {{request_number}}',
            'heading' => 'Your replacement is being processed',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_quality_control' => [
            'label' => 'Replacement In Quality Control',
            'category' => 'orders',
            'subject' => 'Replacement In Quality Control - {{request_number}}',
            'heading' => 'Your replacement is in quality control',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_ready_for_pickup' => [
            'label' => 'Replacement Ready For Pickup',
            'category' => 'orders',
            'subject' => 'Replacement Ready For Pickup - {{request_number}}',
            'heading' => 'Your replacement is ready for pickup',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_shipped' => [
            'label' => 'Replacement Shipped',
            'category' => 'orders',
            'subject' => 'Replacement Shipped - {{request_number}}',
            'heading' => 'Your replacement has shipped',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_out_for_delivery' => [
            'label' => 'Replacement Out For Delivery',
            'category' => 'orders',
            'subject' => 'Replacement Out For Delivery - {{request_number}}',
            'heading' => 'Your replacement is out for delivery',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_completed' => [
            'label' => 'Replacement Completed',
            'category' => 'orders',
            'subject' => 'Replacement Completed - {{request_number}}',
            'heading' => 'Your replacement is complete',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_message' => [
            'label' => 'Replacement: New Message',
            'category' => 'orders',
            'subject' => 'Replacement: New Message - {{request_number}}',
            'heading' => 'New message about your replacement',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'customer_replacement_updated' => [
            'label' => 'Replacement Updated',
            'category' => 'orders',
            'subject' => 'Replacement Updated - {{request_number}}',
            'heading' => 'Update on your replacement request',
            'body_text' => "Hi {{customer_name}},\n\n{{message}}\n\nRequest: {{request_number}}\nOrder: {{order_number}}\nStatus: {{status}}",
            'button_text' => 'View Request',
            'button_url' => '{{replacement_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'request_number', 'status', 'message', 'replacement_url', 'site_name'],
        ],
        'order_refunded' => [
            'label' => 'Order Refunded',
            'category' => 'orders',
            'subject' => 'Your Order Has Been Refunded Successfully',
            'heading' => 'Order Refund Processed',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has been refunded in the amount of {{amount}}.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'amount', 'site_name'],
        ],
        'order_confirmed' => [
            'label' => 'Order Confirmed',
            'category' => 'orders',
            'subject' => 'Your Order Has Been Confirmed Successfully',
            'heading' => 'Order Confirmed',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has been confirmed.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'site_name'],
        ],
        'order_placed' => [
            'label' => 'Order Placed',
            'category' => 'orders',
            'subject' => "We've Got Your Order!",
            'heading' => 'We Received Your Order',
            'body_text' => "Hi {{customer_name}},\n\nThank you for your order {{order_number}}. Total: {{order_total}}",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'order_total', 'site_name'],
        ],
        'order_shipped' => [
            'label' => 'Order Shipped',
            'category' => 'orders',
            'subject' => 'Great News! Your Order Is On Its Way',
            'heading' => 'Order Shipped',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has shipped! Tracking number: {{tracking_number}}",
            'button_text' => 'Track Order',
            'button_url' => '{{tracking_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'tracking_number', 'tracking_url', 'site_name'],
        ],
        'customer_registration_bonus' => [
            'label' => 'Customer Registration Bonus',
            'category' => 'rewards',
            'subject' => 'Welcome! Registration Bonus Has Been Credited',
            'heading' => 'Registration Bonus Credited',
            'body_text' => "Hi {{customer_name}},\n\nWelcome to {{site_name}}! A bonus of {{bonus_amount}} has been added to your account.",
            'variables' => ['customer_name', 'bonus_amount', 'site_name'],
        ],
        'customer_membership_paused' => [
            'label' => 'Customer Membership Paused',
            'category' => 'membership',
            'subject' => 'Your membership has been paused',
            'heading' => 'Membership Paused',
            'body_text' => "Hi {{customer_name}},

Your {{membership_plan}} membership is paused starting {{pause_start_date}} and will resume {{resume_date}}.

{{credit_amount}} for the unused days of your current cycle has been added to your wallet.",
            'variables' => ['customer_name', 'customer_email', 'membership_plan', 'pause_start_date', 'resume_date', 'credit_amount', 'site_name'],
        ],
        'customer_membership_cancelled' => [
            'label' => 'Customer Membership Cancelled',
            'category' => 'membership',
            'subject' => 'Your membership has been cancelled',
            'heading' => 'Membership Cancelled',
            'body_text' => "Hi {{customer_name}},

Your {{membership_plan}} membership has been cancelled. Your access ends on {{cancellation_date}}.

Prorated refund for unused days: {{refund_amount}}",
            'variables' => ['customer_name', 'customer_email', 'membership_plan', 'cancellation_date', 'refund_amount', 'site_name'],
        ],
        'customer_membership_resumed' => [
            'label' => 'Customer Membership Resumed',
            'category' => 'membership',
            'subject' => 'Your membership has been resumed',
            'heading' => 'Membership Resumed',
            'body_text' => "Hi {{customer_name}},

Your {{membership_plan}} membership is active again. Your next billing date is {{next_billing_date}}.",
            'variables' => ['customer_name', 'customer_email', 'membership_plan', 'next_billing_date', 'site_name'],
        ],
        // Sent by MembershipNotifier. {{update_message}} is the ready-made sentence for the event
        // (plan names, dates and amounts already filled in); the other variables are there for custom wording.
        'customer_membership_upgraded' => [
            'label' => 'Customer Membership Upgraded',
            'category' => 'membership',
            'subject' => 'Your membership has been upgraded',
            'heading' => 'Membership Upgraded',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nThank you for being a member of {{site_name}}.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_downgraded' => [
            'label' => 'Customer Membership Downgraded',
            'category' => 'membership',
            'subject' => 'Your membership plan has changed',
            'heading' => 'Membership Plan Changed',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nThank you for being a member of {{site_name}}.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_plan_changed' => [
            'label' => 'Customer Membership Plan Changed',
            'category' => 'membership',
            'subject' => 'Your membership plan has changed',
            'heading' => 'Membership Plan Changed',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nThank you for being a member of {{site_name}}.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_change_scheduled' => [
            'label' => 'Customer Membership Plan Change Scheduled',
            'category' => 'membership',
            'subject' => 'Your membership plan change is scheduled',
            'heading' => 'Plan Change Scheduled',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nYou keep your current plan until then.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_scheduled_change_cancelled' => [
            'label' => 'Customer Membership Scheduled Change Cancelled',
            'category' => 'membership',
            'subject' => 'Your scheduled membership change was cancelled',
            'heading' => 'Scheduled Change Cancelled',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_reactivated' => [
            'label' => 'Customer Membership Reactivated',
            'category' => 'membership',
            'subject' => 'Your membership is active again',
            'heading' => 'Membership Reactivated',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_auto_renew_on' => [
            'label' => 'Customer Membership Auto-Renewal Turned On',
            'category' => 'membership',
            'subject' => 'Auto-renewal is on for your membership',
            'heading' => 'Auto-Renewal Turned On',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_auto_renew_off' => [
            'label' => 'Customer Membership Auto-Renewal Turned Off',
            'category' => 'membership',
            'subject' => 'Auto-renewal is off for your membership',
            'heading' => 'Auto-Renewal Turned Off',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_deactivated' => [
            'label' => 'Customer Membership Deactivated',
            'category' => 'membership',
            'subject' => 'Your membership has been deactivated',
            'heading' => 'Membership Deactivated',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nIf you have questions, please contact our support team.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_deactivation_scheduled' => [
            'label' => 'Customer Membership Deactivation Scheduled',
            'category' => 'membership',
            'subject' => 'Your membership is scheduled to be deactivated',
            'heading' => 'Deactivation Scheduled',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nIf you have questions, please contact our support team.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_suspended' => [
            'label' => 'Customer Membership Suspended',
            'category' => 'membership',
            'subject' => 'Your membership has been suspended',
            'heading' => 'Membership Suspended',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_restored' => [
            'label' => 'Customer Membership Restored',
            'category' => 'membership',
            'subject' => 'Your membership has been restored',
            'heading' => 'Membership Restored',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_refund' => [
            'label' => 'Customer Membership Refund',
            'category' => 'membership',
            'subject' => 'Your membership refund',
            'heading' => 'Refund Issued',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_pause_started' => [
            'label' => 'Customer Membership Scheduled Pause Started',
            'category' => 'membership',
            'subject' => 'Your membership pause has started',
            'heading' => 'Membership Pause Started',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_confirmation_required' => [
            'label' => 'Customer Membership Confirmation Required',
            'category' => 'membership',
            'subject' => 'Action needed: confirm your membership',
            'heading' => 'Confirm Your Membership',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_ended' => [
            'label' => 'Customer Membership Ended',
            'category' => 'membership',
            'subject' => 'Your membership has ended',
            'heading' => 'Membership Ended',
            'body_text' => "Hi {{customer_name}},\n\n{{update_message}}\n\nYou can rejoin any time from your membership page.",
            'variables' => self::MEMBERSHIP_UPDATE_VARIABLES,
        ],
        'customer_membership_subscription' => [
            'label' => 'Customer Membership Subscription',
            'category' => 'membership',
            'subject' => 'Designed To Customer Club Member',
            'heading' => 'Welcome to Club Membership',
            'body_text' => "Hi {{customer_name}},\n\nCongratulations! You are now subscribed to {{membership_plan}}.",
            'variables' => ['customer_name', 'membership_plan', 'site_name'],
        ],
        'customer_membership_receipt' => [
            'label' => 'Customer Membership Receipt',
            'category' => 'membership',
            'subject' => 'Your membership receipt {{receipt_number}}',
            'heading' => 'Membership Receipt',
            'body_text' => "Hi {{customer_name}},\n\nHere is your receipt for {{membership_plan}}.\n\nReceipt: {{receipt_number}}\nDate: {{receipt_date}}\nBilling period: {{billing_period}}\nPayment method: {{payment_method}}\nSubtotal: {{subtotal}}\nDiscount: {{discount}}\nTax: {{tax}}\nTotal paid: {{amount_paid}}\n\nThank you for being a member of {{site_name}}.",
            'variables' => ['customer_name', 'membership_plan', 'receipt_number', 'receipt_date', 'billing_period', 'payment_method', 'subtotal', 'discount', 'tax', 'amount_paid', 'site_name'],
        ],
        'customer_membership_subscription_renew' => [
            'label' => 'Customer Membership Subscription Renewed',
            'category' => 'membership',
            'subject' => 'Subscription Renewed',
            'heading' => 'Membership Renewed',
            'body_text' => "Hi {{customer_name}},\n\nYour {{membership_plan}} subscription was successfully renewed. Next billing date: {{next_billing_date}}.",
            'variables' => ['customer_name', 'membership_plan', 'next_billing_date', 'site_name'],
        ],
        'wallet_deposit' => [
            'label' => 'Wallet Deposit',
            'category' => 'wallet',
            'subject' => 'Balance Added To Your Account',
            'heading' => 'Account Balance Added',
            'body_text' => "Hi {{customer_name}},\n\nA deposit of {{amount}} was added to your account. Current balance: {{new_balance}}.",
            'variables' => ['customer_name', 'amount', 'new_balance', 'site_name'],
        ],
        'customer_tier_upgradation' => [
            'label' => 'Customer Tier Upgradation',
            'category' => 'membership',
            'subject' => 'Welcome To Royal Customer',
            'heading' => 'Tier Upgraded',
            'body_text' => "Hi {{customer_name}},\n\nCongratulations! You have upgraded to {{new_tier}} status.",
            'variables' => ['customer_name', 'new_tier', 'site_name'],
        ],
        'new_order' => [
            'label' => 'New Order Alert',
            'category' => 'orders',
            'subject' => 'Notice! New Order Placed Successfully',
            'heading' => 'New Order Received',
            'body_text' => "Notice: New order {{order_number}} of {{order_total}} placed by {{customer_name}}.",
            'variables' => ['customer_name', 'order_number', 'order_total', 'site_name'],
        ],
        'user_registered' => [
            'label' => 'User Registration Welcome',
            'category' => 'system',
            'subject' => 'Welcome to {{site_name}}!',
            'heading' => 'Welcome {{customer_name}}',
            'body_text' => "Hi {{customer_name}},\n\nThank you for signing up at {{site_name}}! We are thrilled to have you.",
            'variables' => ['customer_name', 'customer_email', 'site_name'],
        ],
        'quote_submitted' => [
            'label' => 'Quote Request Submitted',
            'category' => 'sales',
            'subject' => 'Quote Request Received',
            'heading' => 'Quote Request Received',
            'body_text' => "Hi {{customer_name}},\n\nThank you for submitting your quote request {{quote_number}}. Our team will review it and get back to you shortly.",
            'variables' => ['customer_name', 'customer_email', 'quote_number', 'site_name'],
        ],
        'pin_verification' => [
            'label' => 'Security PIN Verification',
            'category' => 'security',
            'subject' => 'Your Security PIN Code',
            'heading' => 'Security PIN Code',
            'body_text' => "Hi {{customer_name}},\n\nYour security PIN code is {{pin_code}}. This code will expire in {{expiry_minutes}} minutes.",
            'variables' => ['customer_name', 'customer_email', 'pin_code', 'expiry_minutes', 'site_name'],
        ],
        'gift_card_issued' => [
            'label' => 'Gift Card Issued',
            'category' => 'rewards',
            'subject' => 'Your Gift Card is Ready!',
            'heading' => 'Gift Card Issued',
            'body_text' => "Hi {{customer_name}},\n\nYou have been issued a gift card with code {{gift_card_code}} valued at {{gift_card_balance}}.",
            'variables' => ['customer_name', 'customer_email', 'gift_card_code', 'gift_card_balance', 'site_name'],
        ],
        'order_cancelled' => [
            'label' => 'Order Cancelled',
            'category' => 'orders',
            'subject' => 'Order Cancellation Notice',
            'heading' => 'Order Cancelled',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has been cancelled.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'reason', 'site_name'],
        ],
        'order_status_changed' => [
            'label' => 'Order Status Updated',
            'category' => 'orders',
            'subject' => 'Update on Your Order {{order_number}}',
            'heading' => 'Order Status Update',
            'body_text' => "Hi {{customer_name}},\n\nThe status of your order {{order_number}} has been updated to {{order_status}}.",
            'variables' => ['customer_name', 'customer_email', 'order_number', 'order_status', 'site_name'],
        ],
        'order_proof_ready' => [
            'label' => 'Order Proof Ready For Review',
            'category' => 'orders',
            'subject' => 'Your Design Proof is Ready for Review – Order #{{order_number}}',
            'heading' => 'Design Proof Ready For Your Approval',
            'body_text' => "Hi {{customer_name}},\n\nGreat news! Our design team has prepared the digital proof for your order {{order_number}} ({{proof_title}}, {{proof_version}}).\n\nPlease review the proof carefully to ensure all details, spellings, colors, and placements meet your expectations before we start production.\n\nResponse Due: {{response_due_date}}",
            'button_text' => 'Review & Approve Proof',
            'button_url' => '{{proof_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'proof_title', 'proof_version', 'response_due_date', 'proof_url', 'site_name'],
        ],
        'order_proof_approved' => [
            'label' => 'Order Proof Approved',
            'category' => 'orders',
            'subject' => 'Proof Approved – Order #{{order_number}} Sent to Production',
            'heading' => 'Proof Approved! Production Underway',
            'body_text' => "Hi {{customer_name}},\n\nThank you for approving the design proof for order {{order_number}} ({{proof_title}}). Your order has been scheduled for production.\n\nOur team is now crafting your items with care. We will notify you as soon as your order is completed and on its way.",
            'button_text' => 'View Order Status',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'proof_title', 'order_url', 'site_name'],
        ],
        'order_proof_revision_requested' => [
            'label' => 'Order Proof Revision Requested',
            'category' => 'orders',
            'subject' => 'Revision Request Received – Order #{{order_number}}',
            'heading' => 'We Received Your Proof Revision Request',
            'body_text' => "Hi {{customer_name}},\n\nWe have received your requested revisions for order {{order_number}} ({{proof_title}}):\n\n\"{{revision_notes}}\"\n\nOur embroidery digitizing and design team is already working on these modifications. We will upload an updated proof for your review shortly.",
            'button_text' => 'View Proof Details',
            'button_url' => '{{proof_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'proof_title', 'revision_notes', 'proof_url', 'site_name'],
        ],
        'order_proof_rejected' => [
            'label' => 'Order Proof Rejected',
            'category' => 'orders',
            'subject' => 'Order Proof Declined – Order #{{order_number}}',
            'heading' => 'Order Proof Declined',
            'body_text' => "Hi {{customer_name}},\n\nThe design proof for order {{order_number}} ({{proof_title}}) has been marked as rejected. Reason: {{rejection_reason}}.\n\nOur customer support and design specialists will reach out to discuss how to best adjust the design to match your requirements.",
            'button_text' => 'View Order Proof',
            'button_url' => '{{proof_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'proof_title', 'rejection_reason', 'proof_url', 'site_name'],
        ],
        'order_proof_customer_reply' => [
            'label' => 'Customer Replied to Order Proof (Team)',
            'category' => 'orders',
            'audience' => 'admin',
            'subject' => 'Customer Reply on Proof {{proof_code}} – Order #{{order_number}}',
            'heading' => 'New Customer Reply',
            'body_text' => "{{customer_name}} replied to proof {{proof_code}} ({{proof_title}}, {{proof_version}}) for order {{order_number}}:\n\n\"{{comment_text}}\"\n\nAttachments: {{attachment_count}}",
            'button_text' => 'Open Order Proofs',
            'button_url' => '{{admin_proof_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'proof_code', 'proof_title', 'proof_version', 'comment_text', 'attachment_count', 'admin_proof_url', 'site_name'],
        ],
        'order_proof_comment_added' => [
            'label' => 'New Comment on Order Proof',
            'category' => 'orders',
            'subject' => 'New Message Regarding Proof for Order #{{order_number}}',
            'heading' => 'New Comment on Your Proof',
            'body_text' => "Hi {{customer_name}},\n\nA new message was posted regarding the proof for order {{order_number}} by {{commenter_name}}:\n\n\"{{comment_text}}\"",
            'button_text' => 'Reply to Message',
            'button_url' => '{{proof_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'commenter_name', 'comment_text', 'proof_url', 'site_name'],
        ],
        'order_verification_required' => [
            'label' => 'Order Verification Required',
            'category' => 'orders',
            'subject' => 'Action Required: Please Verify Your Order #{{order_number}}',
            'heading' => 'Order Verification Required',
            'body_text' => "Hi {{customer_name}},\n\nTo safeguard your account and ensure authorized payment, we require additional verification for order {{order_number}}.\n\nReason: {{verification_reason}}\nRequired Documents: {{required_documents}}\nDeadline: {{deadline_date}}\n\nPlease submit the requested documents through your secure customer portal before the deadline to prevent delay or automatic cancellation.",
            'button_text' => 'Complete Verification',
            'button_url' => '{{verification_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'verification_reason', 'required_documents', 'deadline_date', 'verification_url', 'site_name'],
        ],
        'order_verification_submitted' => [
            'label' => 'Verification Documents Submitted',
            'category' => 'orders',
            'subject' => 'Documents Received – Order #{{order_number}} Under Review',
            'heading' => 'Verification Documents Received',
            'body_text' => "Hi {{customer_name}},\n\nThank you for submitting your verification documents for order {{order_number}}.\n\nOur security team is actively reviewing the provided documentation. Verification is typically completed within 1 business day. We will notify you immediately once the review is finalized.",
            'button_text' => 'Check Verification Status',
            'button_url' => '{{verification_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'verification_url', 'site_name'],
        ],
        'order_verification_approved' => [
            'label' => 'Order Verification Approved',
            'category' => 'orders',
            'subject' => 'Verification Approved – Order #{{order_number}} Cleared',
            'heading' => 'Order Verification Approved',
            'body_text' => "Hi {{customer_name}},\n\nGreat news! Your verification documents for order {{order_number}} have been successfully reviewed and approved.\n\nYour order is now fully cleared and has resumed normal processing and production.",
            'button_text' => 'View Order Status',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'order_url', 'site_name'],
        ],
        'order_verification_declined' => [
            'label' => 'Order Verification Declined',
            'category' => 'orders',
            'subject' => 'Verification Unsuccessful – Order #{{order_number}}',
            'heading' => 'Order Verification Declined',
            'body_text' => "Hi {{customer_name}},\n\nWe were unable to verify your order {{order_number}}. Reason: {{decline_reason}}.\n\nAs a result, your order cannot be processed. Any authorizations will be released or refunded according to our standard policies. If you have questions or believe this was an error, please contact our support team.",
            'button_text' => 'Contact Support',
            'button_url' => '{{support_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'decline_reason', 'support_url', 'site_name'],
        ],
        'order_verification_more_info' => [
            'label' => 'Additional Verification Info Needed',
            'category' => 'orders',
            'subject' => 'Action Needed: Additional Documents for Order #{{order_number}}',
            'heading' => 'Additional Information Needed',
            'body_text' => "Hi {{customer_name}},\n\nAfter reviewing your submitted documents for order {{order_number}}, our team requires additional details or clearer images:\n\n\"{{notes}}\"\nRequired Documents: {{required_documents}}\n\nPlease upload the requested items as soon as possible so we can proceed with your order.",
            'button_text' => 'Upload Additional Documents',
            'button_url' => '{{verification_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'notes', 'required_documents', 'verification_url', 'site_name'],
        ],
        'order_proof_required' => [
            'label' => 'Order Proof Required',
            'category' => 'orders',
            'subject' => 'We Are Preparing Your Design Proof – Order #{{order_number}}',
            'heading' => 'Your Design Proof is Being Prepared',
            'body_text' => "Hi {{customer_name}},

Our design team is preparing a proof of your artwork for order {{order_number}}.

{{status_note}}

As soon as it is ready we will email you, and it will appear under Order Proofs in your account, where you can approve it or ask for changes. Production starts once you approve it.",
            'button_text' => 'View Order Proofs',
            'button_url' => '{{proof_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'status_note', 'proof_url', 'site_name'],
        ],
        'order_in_production' => [
            'label' => 'Order In Production',
            'category' => 'orders',
            'subject' => 'Production Started – Order #{{order_number}} is Being Made',
            'heading' => 'Your Order is in Production',
            'body_text' => "Hi {{customer_name}},\n\nExciting news! Your order {{order_number}} has officially entered production. Our artisans and precision embroidery machines are crafting your custom items.\n\nEstimated completion: {{estimated_delivery}}.",
            'button_text' => 'Track Order Progress',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'estimated_delivery', 'order_url', 'site_name'],
        ],
        'order_ready_for_pickup' => [
            'label' => 'Order Ready For Pickup',
            'category' => 'orders',
            'subject' => 'Ready for Pickup! Order #{{order_number}}',
            'heading' => 'Your Order is Ready for Pickup',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} is packaged and ready for collection!\n\nPickup Location: {{pickup_location_name}}\nAddress: {{pickup_address}}\nHours: {{pickup_hours}}\n\nPlease bring your order confirmation number or a valid photo ID when picking up.",
            'button_text' => 'View Pickup Directions',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'pickup_location_name', 'pickup_address', 'pickup_hours', 'order_url', 'site_name'],
        ],
        'order_on_hold' => [
            'label' => 'Order Temporarily On Hold',
            'category' => 'orders',
            'subject' => 'Notice: Order #{{order_number}} is Temporarily On Hold',
            'heading' => 'Order Temporarily On Hold',
            'body_text' => "Hi {{customer_name}},\n\nYour order {{order_number}} has been temporarily placed on hold.\n\nReason: {{hold_reason}}\n\nPlease review your order or contact our customer support team to resolve this issue as soon as possible.",
            'button_text' => 'Review Order Details',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'hold_reason', 'order_url', 'site_name'],
        ],
        'order_cancellation_requested' => [
            'label' => 'Order Cancellation Requested',
            'category' => 'orders',
            'subject' => 'Cancellation Request Received – Order #{{order_number}}',
            'heading' => 'Cancellation Request Received',
            'body_text' => "Hi {{customer_name}},\n\nWe received your request to cancel order {{order_number}}.\n\nReason: {{cancellation_reason}}\n\nOur fulfillment team is checking if your order can still be cancelled before production or shipping begins. We will notify you with the outcome shortly.",
            'button_text' => 'View Order',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'cancellation_reason', 'order_url', 'site_name'],
        ],
        'order_cancellation_rejected' => [
            'label' => 'Order Cancellation Request Declined',
            'category' => 'orders',
            'subject' => 'Unable to Cancel Order #{{order_number}}',
            'heading' => 'Cancellation Request Declined',
            'body_text' => "Hi {{customer_name}},\n\nWe were unable to cancel order {{order_number}} because it has already progressed past the cancellation window into active production or shipment.\n\nReason: {{reason}}\n\nYour order will proceed towards delivery as scheduled. Please check our return policy if you wish to return eligible items once received.",
            'button_text' => 'Track Your Package',
            'button_url' => '{{order_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'reason', 'order_url', 'site_name'],
        ],
        'customer_refund_more_info' => [
            'label' => 'Customer Refund More Info Needed',
            'category' => 'financial',
            'subject' => 'Additional Information Needed for Refund – Order #{{order_number}}',
            'heading' => 'Information Needed for Refund',
            'body_text' => "Hi {{customer_name}},\n\nRegarding your refund request for order {{order_number}}, we need additional information:\n\n\"{{notes}}\"\n\nPlease reply with the requested information so our finance team can proceed.",
            'button_text' => 'View Refund Status',
            'button_url' => '{{refund_url}}',
            'variables' => ['customer_name', 'customer_email', 'order_number', 'notes', 'refund_url', 'site_name'],
        ],
        'dispute_opened' => [
            'label' => 'Dispute Case Opened',
            'category' => 'support',
            'subject' => 'Dispute Received – Case #{{dispute_number}} (Order #{{order_number}})',
            'heading' => 'Dispute Case Received',
            'body_text' => "Hi {{customer_name}},\n\nWe have received your dispute case {{dispute_number}} regarding order {{order_number}}.\n\nIssue Type: {{dispute_type}}\nDescription: {{description}}\n\nA dedicated resolution specialist has been assigned to investigate the matter. We will keep you updated as we review the case.",
            'button_text' => 'View Dispute Status',
            'button_url' => '{{dispute_url}}',
            'variables' => ['customer_name', 'customer_email', 'dispute_number', 'order_number', 'dispute_type', 'description', 'dispute_url', 'site_name'],
        ],
        'dispute_under_review' => [
            'label' => 'Dispute Under Review',
            'category' => 'support',
            'subject' => 'Dispute Update: Case #{{dispute_number}} Under Review',
            'heading' => 'Dispute Investigation In Progress',
            'body_text' => "Hi {{customer_name}},\n\nYour dispute case {{dispute_number}} for order {{order_number}} is currently under formal review by our dispute management team.\n\nWe are actively investigating the order history, communication logs, and evidence provided. We aim to reach a resolution within 2-3 business days.",
            'button_text' => 'Check Dispute Timeline',
            'button_url' => '{{dispute_url}}',
            'variables' => ['customer_name', 'customer_email', 'dispute_number', 'order_number', 'dispute_url', 'site_name'],
        ],
        'dispute_awaiting_response' => [
            'label' => 'Dispute Awaiting Customer Response',
            'category' => 'support',
            'subject' => 'Action Required: Response Needed on Dispute #{{dispute_number}}',
            'heading' => 'Response Needed for Dispute',
            'body_text' => "Hi {{customer_name}},\n\nOur team needs additional information from you regarding dispute {{dispute_number}} (Order {{order_number}}):\n\n\"{{notes}}\"\n\nPlease submit your reply through your customer portal so we can proceed toward a fair resolution.",
            'button_text' => 'Respond to Dispute',
            'button_url' => '{{dispute_url}}',
            'variables' => ['customer_name', 'customer_email', 'dispute_number', 'order_number', 'notes', 'dispute_url', 'site_name'],
        ],
        'dispute_resolved' => [
            'label' => 'Dispute Resolved',
            'category' => 'support',
            'subject' => 'Dispute Resolved – Case #{{dispute_number}} (Order #{{order_number}})',
            'heading' => 'Dispute Resolved',
            'body_text' => "Hi {{customer_name}},\n\nYour dispute case {{dispute_number}} regarding order {{order_number}} has been resolved.\n\nResolution Summary: {{resolution_notes}}\n\nThank you for working with us to reach a solution. Please review the full case details in your portal.",
            'button_text' => 'View Resolution',
            'button_url' => '{{dispute_url}}',
            'variables' => ['customer_name', 'customer_email', 'dispute_number', 'order_number', 'resolution_notes', 'dispute_url', 'site_name'],
        ],
        'dispute_closed' => [
            'label' => 'Dispute Case Closed',
            'category' => 'support',
            'subject' => 'Dispute Closed – Case #{{dispute_number}}',
            'heading' => 'Dispute Case Closed',
            'body_text' => "Hi {{customer_name}},\n\nThis is to notify you that dispute case {{dispute_number}} for order {{order_number}} has been closed.\n\nIf you have any further questions or require additional assistance, please reach out to our support team.",
            'button_text' => 'View Case Record',
            'button_url' => '{{dispute_url}}',
            'variables' => ['customer_name', 'customer_email', 'dispute_number', 'order_number', 'dispute_url', 'site_name'],
        ],
    ];

    /** Creates the missing templates: a Customer and a Business version of each one. */
    public function ensureDefaultTemplates(): void
    {
        $have = EmailTemplate::query()->whereNotNull('event_key')->get(['event_key', 'audience'])
            ->mapWithKeys(fn ($t) => [$t->event_key . '|' . $t->audience => true])->all();

        foreach (self::templateKeys() as $eventKey) {
            foreach (EmailCatalog::AUDIENCES as $audience) {
                if (isset($have[$eventKey . '|' . $audience]) || ! ($content = self::defaultContent($eventKey, $audience))) {
                    continue;
                }
                $toTeam = (self::EVENTS[$eventKey]['audience'] ?? 'customer') === 'admin' && ! EmailCatalog::has($eventKey);
                EmailTemplate::firstOrCreate(
                    ['slug' => $audience === 'business' ? $eventKey . '-business' : $eventKey],
                    $content + [
                        'event_key' => $eventKey,
                        'audience' => $audience,
                        'footer_text' => 'Mecarvi Embroidery',
                        'status' => 'published',
                        'send_to_customer' => ! $toTeam,
                        'send_to_admin' => $toTeam,
                        'admin_recipients' => [],
                    ]
                );
            }
        }
    }

    /** Every event that sends an email: the approved list first, then the other emails the site sends. */
    public static function templateKeys(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(EmailCatalog::all()),
            array_filter(array_keys(self::EVENTS), fn ($key) => ! EmailCatalog::isRetired($key))
        )));
    }

    /** The starting content of a template; null when it does not exist for this audience (team emails have one version). */
    public static function defaultContent(string $eventKey, string $audience): ?array
    {
        if ($listed = EmailCatalog::content($eventKey, $audience)) {
            $definition = EmailCatalog::all()[$eventKey];

            return $listed + ['module' => $definition['module'], 'section' => $definition['group']];
        }
        $definition = self::EVENTS[$eventKey] ?? null;
        if (! $definition || ($audience === 'business' && ($definition['audience'] ?? 'customer') === 'admin')) {
            return null;
        }

        return [
            'name' => $definition['label'],
            'subject' => $definition['subject'],
            'category' => $definition['category'],
            'heading' => $definition['heading'],
            'body_text' => $audience === 'business'
                ? str_replace('{{customer_name}},', '{{business_name}},', $definition['body_text'])
                : $definition['body_text'],
            'button_text' => $definition['button_text'] ?? null,
            'button_url' => $definition['button_url'] ?? null,
            'variables' => array_values(array_unique(array_merge($definition['variables'], ['business_name']))),
            'module' => 'other',
            'section' => ($definition['audience'] ?? 'customer') === 'admin' ? 'Emails to the Team' : 'Other Emails',
        ];
    }

    public function setting(): EmailNotificationSetting
    {
        $setting = EmailNotificationSetting::firstOrCreate([], [
            'is_enabled' => true,
            'mailer' => 'smtp',
            'smtp_host' => env('MAIL_HOST') ?: config('mail.mailers.smtp.host'),
            'smtp_port' => env('MAIL_PORT') ?: config('mail.mailers.smtp.port', 587),
            'smtp_username' => env('MAIL_USERNAME') ?: config('mail.mailers.smtp.username'),
            'smtp_encryption' => env('MAIL_ENCRYPTION') ?: config('mail.mailers.smtp.encryption', 'tls'),
            'from_name' => 'Mecarvi Embroidery',
            'from_email' => config('mail.from.address', 'noreply@mecarvi.com'),
        ]);

        if (empty($setting->from_name) || strtolower($setting->from_name) === 'laravel') {
            $setting->from_name = 'Mecarvi Embroidery';
            $setting->save();
        }

        return $setting;
    }

    /**
     * Sends after the work that caused it is saved (and, on the website, after the page has answered),
     * so an email never goes out for a change that was rolled back and never slows the change down.
     */
    public static function queue(string $eventKey, array|\Closure $data, ?string $email, array $options = []): void
    {
        // A closure is read when the email goes out: files and history lines saved after the record are then there.
        if (! filled($email) && ($data instanceof \Closure || ! filled($data['customer_email'] ?? null))) {
            return;
        }
        $send = function () use ($eventKey, $data, $email, $options) {
            try {
                app(self::class)->sendEvent($eventKey, $data instanceof \Closure ? $data() : $data, $email, $options['channels'] ?? null, $options['to_admin'] ?? true, $options);
            } catch (\Throwable $e) {
                Log::error("Email [{$eventKey}] failed: " . $e->getMessage());
            }
        };
        \Illuminate\Support\Facades\DB::afterCommit(fn () => app()->runningInConsole() ? $send() : app()->terminating($send));
    }

    /**
     * $channels limits what the customer gets ('email', 'sms'); null sends on every channel.
     *
     * $options:
     *  - about: the model the email is about; its activity log gets an "Email Sent" line
     *  - once: a key; an email with the same key is only ever sent one time to this address
     *  - audience: 'customer' or 'business'; found from the account when left out
     *  - activity: false when the caller writes the activity log itself
     *  - unless_sent: event names; skipped when one of them was just sent about the same thing
     *  - pdf: [kind, id] of the document to attach (see DocumentLinks)
     */
    public function sendEvent(string $eventKey, array $data, ?string $customerEmail = null, ?array $channels = null, bool $toAdmin = true, array $options = []): array
    {
        $eventKey = EmailCatalog::resolve($eventKey, $data);
        if (in_array($eventKey, EmailCatalog::NOT_EMAILED, true)) {
            return [];
        }
        $this->ensureDefaultTemplates();

        if (! $customerEmail) {
            $customerEmail = $data['customer_email'] ?? $data['email'] ?? $data['contact_email'] ?? $data['recipient_email'] ?? $data['supplier_email'] ?? null;
        }

        $category = $this->getEventNotificationCategory($eventKey);
        $setting = $this->setting();
        $user = $customerEmail ? \App\Models\User::whereRaw('LOWER(email) = ?', [strtolower(trim($customerEmail))])->first() : null;
        $audience = $options['audience'] ?? self::audienceFor($user, $data);
        $data = $this->withCommonData($data, $user, $audience, $customerEmail);
        $template = self::template($eventKey, $audience);
        $results = [];
        $options['audience'] = $audience;

        $about = $options['about'] ?? null;
        if ($about && ! empty($options['unless_sent']) && EmailNotificationLog::whereIn('event_key', $options['unless_sent'])
            ->where('related_type', class_basename($about))->where('related_id', $about->getKey())
            ->where('created_at', '>=', now()->subMinutes(2))->exists()) {
            return [];
        }

        // The same email for the same thing is never sent twice.
        $recipient = strtolower(trim((string) $customerEmail));
        $options['dedupe_key'] = isset($options['once'])
            ? Str::limit($eventKey . '|' . $options['once'], 140, '') . '|' . substr(md5($recipient), 0, 12)
            : 'auto|' . md5($eventKey . '|' . $recipient . '|' . ($options['dedupe'] ?? json_encode(array_diff_key($data, ['date' => 1, 'time' => 1, 'date_time' => 1]))));
        $repeat = EmailNotificationLog::where('dedupe_key', $options['dedupe_key'])
            ->where('recipient_type', 'customer')
            ->whereIn('status', ['sent', 'pending'])
            ->when(! isset($options['once']), fn ($q) => $q->where('created_at', '>=', now()->subMinutes(2)))
            ->first();
        if ($repeat) {
            return [$repeat];
        }
        $data = EmailDesignData::complete($eventKey, $data, $user, $customerEmail);

        // Trigger SMS notification if a phone number is provided
        if (($channels === null || in_array('sms', $channels, true)) && isset($data['customer_phone']) && $data['customer_phone']) {
            $this->sendSmsNotification($eventKey, $data, $data['customer_phone']);
        }

        if (! $setting->is_enabled) {
            return [$this->logSkipped($eventKey, $template, $customerEmail ?: 'unknown', 'Email sending is disabled.', $data, $options)];
        }

        if (! $template || $template->status !== 'published') {
            return [$this->logSkipped($eventKey, $template, $customerEmail ?: 'unknown', 'No active template for this event.', $data, $options)];
        }

        if ($template->send_to_customer && $customerEmail && ($channels === null || in_array('email', $channels, true))) {
            if (! EmailCatalog::alwaysSent($eventKey) && ! $this->isNotificationEnabledForUser($customerEmail, $category, 'email')) {
                $results[] = $this->logSkipped(
                    $eventKey,
                    $template,
                    $customerEmail,
                    "Notification skipped: customer has disabled email notifications for this category ({$category}).",
                    $data,
                    $options
                );
            } else {
                $log = $this->sendTo($eventKey, $template, $customerEmail, 'customer', $data, $options);
                $results[] = $log;
                if (($options['activity'] ?? true) && EmailCatalog::has($eventKey)) {
                    EmailActivityRecorder::record($template->module ?: 'other', $template->name, $customerEmail, $data, $options['about'] ?? null, $log->status === 'sent');
                }
            }
        }

        if ($toAdmin && $template->send_to_admin) {
            foreach ($this->adminRecipients($template, $setting) as $adminEmail) {
                $results[] = $this->sendTo($eventKey, $template, $adminEmail, 'admin', $data, $options);
            }
        }

        return $results;
    }

    /** The saved template of an event; team emails have one version, used for every account. */
    public static function template(string $eventKey, string $audience): ?EmailTemplate
    {
        $rows = EmailTemplate::where('event_key', $eventKey)->get();

        return $rows->firstWhere('audience', $audience) ?: $rows->firstWhere('audience', 'customer');
    }

    /** Business accounts get the Business version, everyone else the Customer version. */
    public static function audienceFor(?\App\Models\User $user, array $data = []): string
    {
        if ($user) {
            return LoyaltyService::isBusinessUser($user) ? 'business' : 'customer';
        }

        return filled($data['business_name'] ?? null) || filled($data['company_name'] ?? null) ? 'business' : 'customer';
    }

    /** The text message of a template that is sent by SMS (phone verification code). */
    public function smsText(string $eventKey, array $data, string $audience = 'customer'): string
    {
        $this->ensureDefaultTemplates();
        $template = self::template($eventKey, $audience);
        $text = $template && $template->status === 'published' ? (string) $template->body_text : '';

        return trim($this->replaceVariables($text !== '' ? $text : (string) (EmailCatalog::content($eventKey, $audience)['body_text'] ?? ''),
            $data + ['site_name' => config('app.name', 'Mecarvi Embroidery')]));
    }

    /** Names and page links every template can use. Links open the panel of the account's own type. */
    private function withCommonData(array $data, ?\App\Models\User $user, string $audience, ?string $email): array
    {
        $personal = rtrim((string) (config('services.user_panel.url') ?: url('/')), '/');
        $panel = $audience === 'business' ? rtrim((string) config('services.business_panel.url'), '/') : $personal;
        $data['customer_name'] = ($data['customer_name'] ?? null) ?: ($user?->name ?: 'Customer');
        $data['business_name'] = ($data['business_name'] ?? null) ?: ($user?->business_name ?: (($data['company_name'] ?? null) ?: $data['customer_name']));
        $data['customer_email'] = ($data['customer_email'] ?? null) ?: $email;
        $data['site_name'] = $data['site_name'] ?? config('app.name', 'Mecarvi Embroidery');
        $data += [
            'date' => now()->format('M j, Y'),
            'time' => now()->format('g:i A T'),
            'date_time' => EmailDesignData::moment(),
            'first_name' => EmailDesignData::firstName($data['customer_name']),
            'account_url' => $panel . '/account-profile',
            'address_url' => $panel . '/account-profile',
            'orders_url' => $panel . '/orders',
            'order_url' => $panel . '/orders',
            'refund_url' => $panel . '/refunds',
            'membership_url' => $panel . '/memberships',
            'gift_card_url' => $panel . '/gift-cards',
            'voucher_url' => $panel . ($audience === 'business' ? '/business-vouchers' : '/vouchers'),
            'affiliate_url' => $panel . '/affiliate-information',
            'ticket_url' => $panel . '/support-tickets',
            'dispute_url' => $panel . '/order-disputes',
            'download_url' => $panel . '/downloads',
            'vault_url' => $panel . ($audience === 'business' ? '/business-vault' : '/mecarvi-vault'),
            'loyalty_url' => $panel . '/loyalty-rewards',
            'payment_methods_url' => $panel . '/payment-methods',
            'report_url' => $panel . '/reported-products',
            'question_url' => $panel . '/product-questions',
            'review_url' => $panel . '/product-reviews',
            'forgot_password_url' => $panel . '/forgot-password',
            'gift_card_order_url' => $panel . '/gift-cards',
            'payout_url' => $panel . '/affiliate-information',
            'payout_info_url' => $panel . '/affiliate-information',
            'shop_url' => $website = rtrim((string) (config('services.website.url') ?: url('/')), '/'),
            'terms_url' => $website . '/affiliate-program',
        ];
        $data['support_url'] = $panel . '/support-tickets';
        $data['track_url'] = ($data['tracking_url'] ?? null) ?: $data['order_url'];
        // Links that were built for the personal panel open the business panel for a business account.
        if ($panel !== $personal && $personal !== '') {
            foreach ($data as $key => $value) {
                if (is_string($value) && str_ends_with((string) $key, '_url') && ($value === $personal || str_starts_with($value, $personal . '/'))) {
                    $data[$key] = $panel . substr($value, strlen($personal));
                }
            }
        }

        return $data;
    }

    public function sendTest(string $recipientEmail, array $override = []): EmailNotificationLog
    {
        $this->ensureDefaultTemplates();

        $audience = $override['audience'] ?? 'customer';
        $template = self::template($override['event_key'] ?? 'order_placed', $audience);
        // Every variable of the template gets a readable example.
        $examples = collect($template?->variables ?? [])->mapWithKeys(fn ($v) => [$v => match (true) {
            str_ends_with($v, '_url') => $this->panelUrl('/'),
            str_ends_with($v, 'balance') || str_contains($v, 'amount') => '$50.00',
            str_ends_with($v, 'date') || str_ends_with($v, 'deadline') => now()->addDays(7)->format('M j, Y'),
            str_ends_with($v, '_number') || str_ends_with($v, '_code') => strtoupper(Str::substr($v, 0, 3)) . '-TEST-001',
            default => 'Example ' . str_replace('_', ' ', $v),
        }])->all();
        $data = array_merge($examples, [
            'business_name' => 'Test Business',
            'customer_name' => 'Test Customer',
            'customer_email' => $recipientEmail,
            'order_number' => 'ORD-TEST-001',
            'order_total' => '$125.00',
            'order_status' => 'pending',
            'site_name' => config('app.name', 'Mecarvi Embroidery'),
            'tracking_number' => 'TEST123456',
            'tracking_url' => url('/'),
            'amount' => '$100.00',
            'amount_due' => '$100.00',
            'due_date' => date('Y-m-d', strtotime('+7 days')),
            'expiry_date' => date('Y-m-d', strtotime('+30 days')),
            'expiry_minutes' => '30',
            'new_balance' => '$250.00',
            'quote_number' => 'QUO-TEST-001',
            'pin_code' => '123456',
            'verification_code' => '123456',
            'gift_card_code' => 'GIFT-TEST-1234',
            'gift_card_balance' => '$100.00',
            'membership_plan' => 'Gold VIP Membership',
            'new_tier' => 'Royal Platinum Tier',
            'reason' => 'Scheduled account update',
            'supplier_name' => 'Test Supplier',
            'artisan_name' => 'Test Artisan',
            'reference_number' => 'REF-998877',
            'claim_id' => 'CLM-001',
            'disbursement_id' => 'DISB-001',
            'payout_id' => 'PAY-001',
            'request_id' => 'REQ-001',
            'product_name' => 'Custom Embroidered Jacket',
            'question' => 'Is this machine washable?',
            'answer' => 'Yes, machine wash on gentle cycle.',
            'reply' => 'Thank you for your response!',
            'message_preview' => 'Hello, I have a question regarding my order.',
            'sender_name' => 'Mecarvi Support',
            'recipient_name' => 'Test Customer',
            'commission_amount' => '$25.00',
            'referral_code' => 'REF123',
            'bonus_amount' => '$10.00',
            'points_redeemed' => '500',
            'reward_description' => '$5 Discount Voucher',
            'next_billing_date' => date('Y-m-d', strtotime('+30 days')),
            'new_email' => $recipientEmail,
            // Order Proof Variables
            'proof_title' => 'Left Chest Logo Proof',
            'proof_version' => 'Version 2',
            'proof_type' => 'Embroidery Digital Mockup',
            'response_due_date' => date('M j, Y', strtotime('+3 days')),
            'proof_url' => $this->panelUrl('/order-proof?order_number=ORD-TEST-001'),
            'rejection_reason' => 'Thread colors do not match brand guidelines.',
            'revision_notes' => 'Please decrease logo width to 3.5 inches and use Pantone 286C blue.',
            'commenter_name' => 'Senior Digitizer',
            'comment_text' => 'We updated the stitch density on the text outline for better clarity.',
            // Order Verification Variables
            'verification_reason' => 'Payment address and cardholder identity confirmation.',
            'required_documents' => 'Government-Issued Photo ID, Payment Card (Front & Back)',
            'deadline_date' => date('M j, Y • 05:00 PM', strtotime('+3 days')),
            'verification_url' => $this->panelUrl('/order-verification?order_number=ORD-TEST-001'),
            'decline_reason' => 'Document image unreadable or mismatched name.',
            'notes' => 'Please re-upload a higher resolution photo of your ID.',
            // Production & Pickup Variables
            'pickup_location_name' => 'Mecarvi Studio & Showroom',
            'pickup_address' => '233 Stray Way Circle, Suite B, McDonough, GA 30253',
            'pickup_hours' => 'Mon-Fri 9:00 AM - 6:00 PM',
            'hold_reason' => 'Awaiting confirmation on embroidery placement dimensions.',
            'cancellation_reason' => 'Customer requested cancellation prior to production.',
            'order_url' => $this->panelUrl('/orders/ORD-TEST-001'),
            'support_url' => url('/support-tickets'),
            'refund_url' => url('/refunds'),
            // Dispute Variables
            'dispute_number' => 'DSP-20260910-123456',
            'dispute_type' => 'Item Stitching Defect',
            'dispute_status' => 'Under Review',
            'description' => 'The logo threading has loose ends on the collar.',
            'resolution_notes' => 'A free replacement has been scheduled for priority production.',
            'dispute_url' => $this->panelUrl('/order-disputes?dispute_number=DSP-20260910-123456'),
        ], $override['data'] ?? []);
        if (EmailDesigns::has($template?->event_key)) {
            // A line without its own example is left out, as in a real email.
            $data = array_filter($data, fn ($v) => ! is_string($v) || ! str_starts_with($v, 'Example '));
            $data = array_diff_key(EmailDesignData::examples($template->event_key), ['customer_email' => 1]) + $data;
            $data = $this->withCommonData($data, null, $audience, $recipientEmail);
            if ($sample = \App\Support\DocumentLinks::sampleUrl($template->event_key)) {
                $data = ['pdf_url' => $sample . '?download=1', 'document_url' => $sample, 'pay_url' => $sample] + $data;
            }
        }

        return $this->sendTo($template?->event_key ?: 'test_email', $template, $recipientEmail, 'test', $data, ['audience' => $audience]);
    }

    public function sendOrderEvent(string $eventKey, EcommerceOrder $order, array $extra = [], ?array $channels = null, bool $toAdmin = true, array $options = []): array
    {
        $order->loadMissing(['items', 'pickupLocation']);
        $payload = array_merge($this->orderData($order), $extra, \App\Support\EmailOrderData::values($eventKey, $order, $extra));

        return $this->sendEvent($eventKey, $payload, $order->customer_email, $channels, $toAdmin, $options + ['about' => $order]);
    }

    /** Emails the team (never the customer) when a customer replies on a proof. */
    public function sendProofReplyToTeam(EcommerceOrderProof $proof, \App\Models\EcommerceOrderProofComment $comment): array
    {
        $proof->loadMissing('order.user');
        $order = $proof->order;

        return $this->sendEvent('order_proof_customer_reply', [
            'customer_name' => $order?->customer_name ?: ($order?->user?->name ?: 'Customer'),
            'customer_email' => $order?->customer_email ?: $order?->user?->email,
            'order_number' => $order?->order_number ?: ('ORD-' . $proof->order_id),
            'proof_code' => $proof->reference_code ?: '#' . $proof->id,
            'proof_title' => $proof->title ?: 'Design Proof',
            'proof_version' => OrderProofRevisionService::versionOf($proof),
            'comment_text' => $comment->comment,
            'attachment_count' => (string) count((array) ($comment->metadata['attachments'] ?? [])),
            'admin_proof_url' => rtrim((string) config('services.website.url'), '/') . '/admin/order-proofs',
            'site_name' => config('app.name', 'Mecarvi Embroidery'),
        ], null, ['email']);
    }

    public function sendProofEvent(string $eventKey, EcommerceOrderProof $proof, array $extra = [], array $options = []): array
    {
        $proof->loadMissing(['order.items', 'order.user']);
        $order = $proof->order;
        $customerEmail = $order?->customer_email ?: $order?->user?->email;
        $customerName = $order?->customer_name ?: ($order?->user?->name ?: 'Customer');
        $orderNumber = $order?->order_number ?: ('ORD-' . $proof->order_id);
        $meta = is_array($proof->metadata) ? $proof->metadata : [];

        $data = array_merge([
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
            'customer_phone' => $order?->customer_phone,
            'order_number' => $orderNumber,
            'proof_title' => $proof->title ?: 'Design Proof',
            'proof_version' => $meta['version'] ?? ($meta['proof_version'] ?? 'Version 1'),
            'proof_type' => $proof->proof_type ?: 'Embroidery Digital Proof',
            'response_due_date' => $proof->expires_at ? $proof->expires_at->format('M j, Y') : (now()->addDays(3)->format('M j, Y')),
            'rejection_reason' => $proof->rejection_reason ?: ($extra['rejection_reason'] ?? 'Design revisions requested'),
            'revision_notes' => $proof->rejection_reason ?: ($extra['revision_notes'] ?? ($extra['reason'] ?? 'Revisions requested')),
            'commenter_name' => $extra['commenter_name'] ?? 'Mecarvi Design Team',
            'comment_text' => $extra['comment_text'] ?? ($meta['message_to_customer'] ?? ''),
            'proof_url' => $this->panelUrl('/order-proof?order_number=' . urlencode($orderNumber)),
            'order_url' => $this->panelUrl('/orders/' . urlencode($orderNumber)),
            'site_name' => config('app.name', 'Mecarvi Embroidery'),
        ], $extra);

        return $this->sendEvent($eventKey, $data, $customerEmail, null, true, $options + ['about' => $order]);
    }

    public function sendVerificationEvent(string $eventKey, EcommerceOrderVerification $verification, array $extra = [], array $options = []): array
    {
        $verification->loadMissing(['order.items', 'user']);
        $order = $verification->order;
        $user = $verification->user;
        $customerEmail = $order?->customer_email ?: $user?->email;
        $customerName = $order?->customer_name ?: ($user?->name ?: 'Customer');
        $orderNumber = $verification->order_number ?: ($order?->order_number ?? 'Order');

        $reqDocs = $verification->required_documents;
        if (is_array($reqDocs)) {
            $reqDocsStr = implode(', ', $reqDocs);
        } else {
            $reqDocsStr = (string) ($reqDocs ?: 'Government-issued ID or Payment Card verification');
        }


        $data = array_merge([
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
            'customer_phone' => $order?->customer_phone,
            'order_number' => $orderNumber,
            'verification_reason' => $verification->reason_text ?: 'Identity and payment security verification',
            'required_documents' => $reqDocsStr,
            'decline_reason' => $verification->decline_reason ?: ($extra['decline_reason'] ?? 'Unable to verify supporting documents'),
            'notes' => $extra['notes'] ?? ($verification->reason_text ?: 'Please provide the requested documents to clear your order.'),
            'verification_url' => $this->panelUrl('/order-verification?order_number=' . urlencode($orderNumber)),
            'order_url' => $this->panelUrl('/orders/' . urlencode($orderNumber)),
            'support_url' => url('/support-tickets'),
            'site_name' => config('app.name', 'Mecarvi Embroidery'),
        ], $extra, \App\Support\EmailHoldData::verification($eventKey, $verification, $extra));

        return $this->sendEvent($eventKey, $data, $customerEmail, null, true, $options + ['about' => $order]);
    }

    public function sendDisputeEvent(string $eventKey, EcommerceDispute $dispute, array $extra = [], array $options = []): array
    {
        $dispute->loadMissing(['order.items', 'user']);
        $order = $dispute->order;
        $user = $dispute->user;
        $customerEmail = $dispute->email ?: ($order?->customer_email ?: $user?->email);
        $customerName = $dispute->customer_name ?: ($order?->customer_name ?: ($user?->name ?: 'Customer'));
        $orderNumber = $dispute->order_number ?: ($order?->order_number ?? 'N/A');

        $data = array_merge([
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
            'customer_phone' => $dispute->phone ?: $order?->customer_phone,
            'order_number' => $orderNumber,
            'dispute_number' => $dispute->dispute_number,
            'dispute_type' => $dispute->type ?: ($dispute->dispute_type_name ?: 'Order Dispute'),
            'amount' => (float) $dispute->amount > 0 ? '$' . number_format((float) $dispute->amount, 2) : null,
            'resolution' => $dispute->resolution_type,
            'resolution_amount' => (float) $dispute->resolution_amount > 0 ? '$' . number_format((float) $dispute->resolution_amount, 2) : null,
            'refund_method' => $dispute->refund_method,
            'dispute_status' => $dispute->status ?: 'Open',
            'description' => $dispute->description ?: 'Dispute details submitted.',
            'notes' => $extra['notes'] ?? ($extra['message'] ?? 'Please provide additional clarification.'),
            'resolution_notes' => $extra['resolution_notes'] ?? ($extra['notes'] ?? 'The dispute has been reviewed and resolved.'),
            'dispute_url' => $this->panelUrl('/order-disputes?dispute_number=' . urlencode($dispute->dispute_number)),
            'order_url' => $this->panelUrl('/orders/' . urlencode($orderNumber)),
            'site_name' => config('app.name', 'Mecarvi Embroidery'),
        ], $extra);

        return $this->sendEvent($eventKey, $data, $customerEmail, null, true, $options + ['about' => $dispute]);
    }

    /** Links in emails open the customer's account site, not this API. */
    private function panelUrl(string $path): string
    {
        return rtrim((string) (config('services.user_panel.url') ?: url('/')), '/') . $path;
    }

    public function orderData(EcommerceOrder $order): array
    {
        $amountStr = '$' . number_format((float) $order->total_amount, 2);
        $pickup = $order->pickupLocation;
        $meta = is_array($order->metadata) ? $order->metadata : [];

        return [
            'customer_name' => $order->customer_name ?: 'Customer',
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'order_number' => $order->order_number,
            'amount' => $amountStr,
            'order_total' => $amountStr,
            'order_status' => Str::headline((string) $order->status),
            'tracking_number' => $order->tracking_number ?: '',
            'tracking_url' => $order->tracking_url ?: '',
            'tracking_carrier' => $order->tracking_carrier ?: '',
            'carrier' => $order->tracking_carrier ?: '',
            'order_date' => optional($order->created_at)->format('M j, Y') ?: '',
            'fulfillment_method' => \App\Support\OrderStatus::methodLabel(\App\Support\OrderStatus::fulfillmentMethod($order)),
            'delivered_at' => optional($order->delivered_at)->format('M j, Y') ?: '',
            'reason' => '',
            'delay_reason' => '',
            'estimated_delivery' => optional($order->estimated_delivery_at)->format('M j, Y') ?: '',
            'pickup_location_name' => $pickup?->name ?: 'Mecarvi Embroidery Store & Pickup',
            'pickup_address' => $pickup?->address ?: '233 Stray Way Circle, Suite B, McDonough, GA 30253',
            'pickup_hours' => \App\Support\EmailOrderData::hours($pickup),
            'hold_reason' => $meta['hold_reason'] ?? '',
            'cancellation_reason' => $meta['cancellation_reason'] ?? '',
            'refund_amount' => (float) ($meta['refund_amount'] ?? 0) > 0 ? '$' . number_format((float) $meta['refund_amount'], 2) : '',
            'refund_method' => (float) ($meta['refund_amount'] ?? 0) > 0 ? (string) ($meta['cancellation']['refund_method_label'] ?? '') : '',
            'product_name' => (string) ($order->items->first()?->product_name ?? $order->items->first()?->name ?? ''),
            'order_url' => $this->panelUrl('/orders/' . urlencode($order->order_number)),
            'support_url' => url('/support-tickets'),
            'site_name' => config('app.name', 'Mecarvi Embroidery'),
        ];
    }

    private function sendTo(string $eventKey, ?EmailTemplate $template, string $recipientEmail, string $recipientType, array $data, array $options = []): EmailNotificationLog
    {
        $subject = $this->replaceVariables(EmailDesigns::word($template?->subject ?: $data['subject'] ?? 'Mecarvi Embroidery', $data), $data);

        $log = EmailNotificationLog::create([
            'event_key' => $eventKey,
            'email_template_id' => $template?->id,
            'recipient_email' => $recipientEmail,
            'recipient_type' => $recipientType,
            'subject' => $subject,
            'status' => 'pending',
            'payload' => self::withoutSecrets($data),
        ] + self::logContext($template, $options));

        try {
            $setting = $this->setting();
            $this->applyMailConfig($setting);

            $fromName = ($setting->from_name && strtolower($setting->from_name) !== 'laravel')
                ? $setting->from_name
                : 'Mecarvi Embroidery';
            $fromEmail = $setting->from_email ?: config('mail.from.address', 'noreply@mecarvi.com');

            Mail::send([], [], function ($message) use ($recipientEmail, $subject, $fromEmail, $fromName, $template, $data, $options) {
                $message->to($recipientEmail)
                    ->from($fromEmail, $fromName)
                    ->subject($subject);

                $html = $this->renderHtml($template, $data, $message);
                $message->html($html);
                $message->text(self::plainText($html));
                if (! empty($options['pdf']) && ($file = \App\Support\DocumentLinks::file(...$options['pdf'])) && strlen($file['body']) < 8 * 1024 * 1024) {
                    $message->attachData($file['body'], $file['name'], ['mime' => $file['mime']]);
                }
            });

            $log->update([
                'status' => 'sent',
                'sent_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $log->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            Log::error('Email notification failed: ' . $e->getMessage(), [
                'event_key' => $eventKey,
                'recipient' => $recipientEmail,
            ]);
        }

        return $log->fresh();
    }

    /** Puts a picture inside the email under a real file name; one used twice is attached once. */
    private function embedPicture($message, string $file): string
    {
        $name = pathinfo($file, PATHINFO_FILENAME) . '-' . substr(md5($file), 0, 6) . '.' . strtolower(pathinfo($file, PATHINFO_EXTENSION) ?: 'png');
        foreach ($message->getSymfonyMessage()->getAttachments() as $part) {
            if ($part->getFilename() === $name) {
                return 'cid:' . $name;
            }
        }

        return $message->embedData((string) file_get_contents($file), $name, mime_content_type($file) ?: 'image/png');
    }

    /** The same email as plain text; mail services trust messages more when it is there. */
    public static function plainText(string $html): string
    {
        $html = preg_replace(['~<(head|style|script)\b.*?</\1>~is', '~<div[^>]*display:none.*?</div>~is'], '', $html);
        $html = preg_replace_callback('~<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>~is', fn ($m) => $m[2] . (str_starts_with($m[1], 'http') ? ' (' . $m[1] . ')' : ''), $html);
        $html = preg_replace(['~\s+~', '~<br\s*/?>|</(p|div|tr|table|h\d|li)>~i', '~</td>~i'], [' ', "\n", ' '], $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_filter(array_map(fn ($l) => trim(preg_replace('~[\s\x{00A0}]+~u', ' ', $l)), explode("\n", $text)), fn ($l) => $l !== '');

        return implode("\n", $lines);
    }

    private function logSkipped(string $eventKey, ?EmailTemplate $template, string $recipientEmail, string $reason, array $data, array $options = []): EmailNotificationLog
    {
        return EmailNotificationLog::create([
            'event_key' => $eventKey,
            'email_template_id' => $template?->id,
            'recipient_email' => $recipientEmail,
            'recipient_type' => 'system',
            'subject' => $template?->subject,
            'status' => 'skipped',
            'error_message' => $reason,
            'payload' => self::withoutSecrets($data),
        ] + self::logContext($template, $options));
    }

    private static function logContext(?EmailTemplate $template, array $options): array
    {
        $about = $options['about'] ?? null;

        return [
            'audience' => $options['audience'] ?? $template?->audience,
            'module' => $template?->module,
            'related_type' => $about ? class_basename($about) : null,
            'related_id' => $about?->getKey(),
            'dedupe_key' => $options['dedupe_key'] ?? null,
        ];
    }

    /** One-time codes and password links are never kept in the log. */
    private static function withoutSecrets(array $data): array
    {
        foreach (EmailCatalog::SECRET_VARIABLES as $key) {
            if (filled($data[$key] ?? null)) {
                $data[$key] = '••••••';
            }
        }

        return $data;
    }

    private function adminRecipients(EmailTemplate $template, EmailNotificationSetting $setting): array
    {
        $recipients = collect($template->admin_recipients ?? [])
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->values()
            ->all();

        if (empty($recipients) && filter_var($setting->reply_to_email, FILTER_VALIDATE_EMAIL)) {
            $recipients[] = $setting->reply_to_email;
        }

        if (empty($recipients) && filter_var($setting->from_email, FILTER_VALIDATE_EMAIL)) {
            $recipients[] = $setting->from_email;
        }

        return array_values(array_unique($recipients));
    }

    private function applyMailConfig(EmailNotificationSetting $setting): void
    {
        if (app()->runningUnitTests()) {
            return; // automated tests never reach the real mail server
        }

        try {
            Mail::purge('smtp');
        } catch (\Throwable) {}

        // On a server with cached settings (config:cache) env() is empty, so the values come from the config.
        $host = $setting->smtp_host ?: env('MAIL_HOST') ?: config('mail.mailers.smtp.host', '127.0.0.1');
        $port = $setting->smtp_port ?: env('MAIL_PORT') ?: config('mail.mailers.smtp.port', 587);
        $encryption = $setting->smtp_encryption ?: env('MAIL_ENCRYPTION') ?: config('mail.mailers.smtp.encryption');
        $username = $setting->smtp_username ?: env('MAIL_USERNAME') ?: config('mail.mailers.smtp.username');
        $password = $setting->getDecryptedSmtpPassword() ?: env('MAIL_PASSWORD') ?: config('mail.mailers.smtp.password');

        $fromName = ($setting->from_name && strtolower($setting->from_name) !== 'laravel')
            ? $setting->from_name
            : 'Mecarvi Embroidery';
        $fromEmail = $setting->from_email ?: env('MAIL_FROM_ADDRESS', config('mail.from.address', 'noreply@mecarvi.com'));

        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp.host', $host);
        Config::set('mail.mailers.smtp.port', $port);
        Config::set('mail.mailers.smtp.encryption', $encryption);
        Config::set('mail.mailers.smtp.username', $username);
        Config::set('mail.mailers.smtp.password', $password);
        Config::set('mail.from.address', $fromEmail);
        Config::set('mail.from.name', $fromName);
    }

    private function renderHtml(?EmailTemplate $template, array $data, ?object $message = null): string
    {
        $heading = $this->replaceVariables($template?->heading ?: $template?->name ?: $data['heading'] ?? 'Mecarvi Embroidery', $data);
        // What people typed (names, messages, reasons) is shown as text, never as HTML.
        $safe = array_map(fn ($v) => is_scalar($v) ? e((string) $v) : $v, $data);
        $body = $this->textToHtml($this->replaceVariables($this->withoutEmptyLines($template?->body_text ?: $template?->body_html ?: $data['body_text'] ?? $data['body'] ?? '', $data), $safe));
        $buttonText = trim($this->replaceVariables(EmailDesigns::word($template?->button_text ?: $data['button_text'] ?? '', $data), $data));
        $buttonUrl = trim($this->replaceVariables($template?->button_url ?: $data['button_url'] ?? '', $data));
        $footerText = $this->replaceVariables($template?->footer_text ?: $data['footer_text'] ?? 'Mecarvi Embroidery', $data);
        $imageUrl = trim($this->replaceVariables($template?->image_url ?: $data['image_url'] ?? '', $data));
        $logoUrl = trim($this->replaceVariables($template?->logo_url ?: $data['logo_url'] ?? '', $data));
        $logoPosition = $template?->logo_position ?: $data['logo_position'] ?? 'left';
        $button = '';
        $imageHtml = '';
        $headerHtml = '<div style="font-size:16px;font-weight:800;color:#111827;">Mecarvi Embroidery</div>';

        $resolveImageSrc = function (string $url) use ($message): string {
            $url = trim($url);
            if ($url === '') {
                return '';
            }

            $path = null;
            if (str_contains($url, '/storage/')) {
                $path = Str::after($url, '/storage/');
            } elseif (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
                $path = ltrim($url, '/');
            }

            if ($path) {
                $localFilePath = storage_path('app/public/' . $path);
                if (!file_exists($localFilePath)) {
                    $localFilePath = public_path('storage/' . $path);
                }
                if (!file_exists($localFilePath)) {
                    $localFilePath = public_path($path);
                }
                if (is_file($localFilePath) && $message) {
                    return $this->embedPicture($message, $localFilePath);
                }
            }

            if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
                return $url;
            }

            return asset(ltrim($url, '/'));
        };

        $imageUrl = $resolveImageSrc($imageUrl);
        $logoUrl = $resolveImageSrc($logoUrl);
        $designed = EmailDesigns::has($template?->event_key);

        if ($buttonText !== '' && $buttonUrl !== '') {
            $safeUrl = e($buttonUrl);
            $button = "<p style=\"margin:28px 0;\"><a href=\"{$safeUrl}\" style=\"display:inline-block;background:#111827;color:#ffffff;text-decoration:none;padding:12px 18px;border-radius:8px;font-weight:700;\">".e($buttonText)."</a></p>";
        }

        if ($imageUrl !== '') {
            $safeImageUrl = e($imageUrl);
            $imageHtml = "<div style=\"margin-bottom:24px;text-align:center;\"><img src=\"{$safeImageUrl}\" alt=\"Notification Image\" style=\"max-width:100%;height:auto;border-radius:8px;display:block;margin:0 auto;\" /></div>";
        }

        if ($logoUrl !== '' && $logoPosition !== 'hidden') {
            $safeLogoUrl = e($logoUrl);
            $textAlign = in_array($logoPosition, ['left', 'center', 'right']) ? $logoPosition : 'left';
            $marginStyle = 'margin:0;';
            if ($textAlign === 'center') {
                $marginStyle = 'margin:0 auto;';
            } elseif ($textAlign === 'right') {
                $marginStyle = 'margin:0 0 0 auto;';
            }
            $headerHtml = "<div style=\"text-align:{$textAlign};\">"
                . "<img src=\"{$safeLogoUrl}\" alt=\"Logo\" style=\"max-height:48px; width:auto; display:block; {$marginStyle}\" />"
                . "</div>";
        }

        if ($designed) {
            $theme = \App\Support\EmailThemeColors::current();
            $html = EmailDesigns::render($template->event_key, [
                'heading' => $this->replaceVariables(EmailDesigns::word($template->heading ?: $template->name, $data), $data),
                'body' => EmailDesigns::word($template->body_text, $data),
                'button_text' => $buttonText,
                'button_url' => $buttonUrl,
                'footer' => (string) $template->footer_text,
                'preview' => (string) $template->preview_text,
                'image' => $imageUrl,
                'logo' => $logoUrl !== '' && $logoPosition !== 'hidden' ? $headerHtml : '',
                'hide_logo' => $logoPosition === 'hidden',
            ], $data, function (string $picture) use ($message, $resolveImageSrc, $theme): string {
                $file = public_path('images/email/' . $picture);
                if (preg_match('/^[\w-]+\.png$/', $picture) && ! is_file($file)) {
                    Log::error('Email picture is missing on this server: public/images/email/' . $picture);

                    return 'missing-picture';
                }
                if (preg_match('/^[\w-]+\.png$/', $picture)) {
                    $shown = $theme ? $theme->picture($file) : $file;
                    if ($message) {
                        return $this->embedPicture($message, $shown);
                    }

                    return $shown === $file ? asset('images/email/' . $picture) : 'data:image/png;base64,' . base64_encode((string) file_get_contents($shown));
                }

                return $resolveImageSrc($picture);
            });

            // A picture that is not on the server is left out (the logo becomes its name), never shown as a broken box.
            $html = preg_replace_callback('/<img src="missing-picture"[^>]*>/', fn ($m) => preg_match('/ alt="([^"]+)" style="([^"]*)"/', $m[0], $a)
                ? '<span style="' . preg_replace('/\b(width|height|display):[^;]*;/', '', $a[2]) . '">' . $a[1] . '</span>' : '', $html);

            return $theme ? $theme->html($html) : $html;
        }

        return '<!doctype html><html><body style="margin:0;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111827;">'
            . '<div style="display:none;max-height:0;overflow:hidden;">'.e($template?->preview_text ?: $data['preview_text'] ?? '').'</div>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f3f4f6;padding:32px 16px;"><tr><td align="center">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">'
            . '<tr><td style="padding:24px 32px;border-bottom:1px solid #e5e7eb;">' . $headerHtml . '</td></tr>'
            . '<tr><td style="padding:32px;">'.$imageHtml.'<h1 style="margin:0 0 18px;font-size:24px;line-height:1.25;color:#111827;">'.e($heading).'</h1>'
            . '<div style="font-size:15px;line-height:1.7;color:#374151;">'.$body.'</div>'.$button.'</td></tr>'
            . '<tr><td style="padding:22px 32px;background:#f9fafb;border-top:1px solid #e5e7eb;font-size:12px;line-height:1.5;color:#6b7280;">'.e($footerText).'</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /** Drops "Label: {{variable}}" lines whose value is empty for this email. */
    private function withoutEmptyLines(string $text, array $data): string
    {
        return preg_replace_callback('/^[^{}\r\n]{1,60}:[ \t]*\{\{\s*([A-Za-z0-9_]+)\s*\}\}[ \t]*(?:\R|\z)/m',
            fn ($m) => filled($data[$m[1]] ?? null) ? $m[0] : '', $text) ?? $text;
    }

    private function textToHtml(string $text): string
    {
        $paragraphs = preg_split("/\R{2,}/", trim($text));

        return collect($paragraphs ?: [])
            ->filter(fn ($paragraph) => trim($paragraph) !== '')
            ->map(fn ($paragraph) => '<p style="margin:0 0 16px;">' . nl2br(trim($paragraph)) . '</p>')
            ->implode('');
    }

    public function replaceVariables(string $content, array $data): string
    {
        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }
            $val = $value === null ? '' : (string) $value;
            $content = str_replace('{{' . $key . '}}', $val, $content);
            $content = str_replace('{{ ' . $key . ' }}', $val, $content);
        }

        // Clean up remaining unreplaced curly-brace variables so raw placeholders aren't displayed to recipients
        return preg_replace('/\{\{\s*[a-zA-Z0-9_]+\s*\}\}/', '', $content);
    }

    public function getEventNotificationCategory(string $eventKey): string
    {
        if ($preference = EmailCatalog::preferenceFor($eventKey)) {
            return $preference;
        }

        return match ($eventKey) {
            'order_placed',
            'order_confirmed',
            'order_processing',
            'order_in_production',
            'order_proof_required',
            'order_ready_for_pickup',
            'order_on_hold',
            'order_shipped',
            'order_out_for_delivery',
            'order_delivered',
            'order_delayed',
            'order_declined',
            'order_cancelled',
            'order_cancellation_requested',
            'order_cancellation_rejected',
            'order_refunded',
            'order_status_changed',
            'customer_cancellation',
            'customer_order_cancellation',
            'order_proof_ready',
            'order_proof_approved',
            'order_proof_revision_requested',
            'order_proof_rejected',
            'order_proof_comment_added',
            'order_verification',
            'order_verification_required',
            'order_verification_submitted',
            'order_verification_approved',
            'order_verification_declined',
            'order_verification_more_info',
            'quote_submitted',
            'quote_ready',
            'quote_revision_requested',
            'customer_qoute_request',
            'approved_qoute' => 'orders_updates',

            'customer_due_soon',
            'customer_refund',
            'customer_refund_more_info',
            'customer_pay_out',
            'customer_credit_requested',
            'customer_credit_verification',
            'customer_loan_disburse',
            'bank_credit_supplier',
            'customer_artisan_commission_withdraw_approved',
            'customer_artisan_withdraw_request_cancelled',
            'customer_artisan_withdraw_request' => 'payments_billing',

            'change_password_confirmation',
            'change_email_confirmation',
            'pin_verification',
            'user_registered',
            'customer_registration_bonus' => 'account_security',

            'gift_card_issued',
            'gift_card_redeemed',
            'gift_card_expired',
            'gift_card_balance_update' => 'gift_cards',

            'customer_membership_subscription',
            'customer_membership_subscription_renew',
            'customer_membership_expire',
            'customer_membership_renewal_reminder',
            'customer_membership_payment_failed',
            'customer_membership_paused',
            'customer_membership_resumed',
            'customer_membership_cancelled',
            'customer_membership_receipt',
            'customer_membership_upgraded',
            'customer_membership_downgraded',
            'customer_membership_plan_changed',
            'customer_membership_change_scheduled',
            'customer_membership_scheduled_change_cancelled',
            'customer_membership_reactivated',
            'customer_membership_auto_renew_on',
            'customer_membership_auto_renew_off',
            'customer_membership_deactivated',
            'customer_membership_deactivation_scheduled',
            'customer_membership_suspended',
            'customer_membership_restored',
            'customer_membership_refund',
            'customer_membership_ended',
            'customer_membership_pause_started',
            'customer_membership_confirmation_required',
            'customer_tier_upgradation',
            'customer_membership_salary_change_pending_approval' => 'memberships',

            'loyalty_point_redemption',
            'loyalty_points_earned',
            'loyalty_points_expiring',
            'loyalty_points_expired',
            'loyalty_points_adjusted',
            'loyalty_tier_upgraded',
            'customer_add_balance',
            'customer_sub_balance',
            'wallet_deposit' => 'loyalty_rewards',

            'promotions',
            'newsletter',
            'marketing_campaign' => 'marketing_promotions',

            'customer_referral_commission',
            'referral_product_commission' => 'affiliate_program',

            'dispute_opened',
            'dispute_under_review',
            'dispute_awaiting_response',
            'dispute_resolved',
            'dispute_closed',
            'message_sent',
            'message_from_customer',
            'customer_product_question',
            'customer_product_question_reply' => 'support_tickets',

            'system_maintenance',
            'service_update',
            'protection_plan_admin_reject',
            'protection_plan_admin_accept',
            'protection_plan_claim_amount',
            'protection_plan_claim_approved',
            'protection_plan_claim_submitted' => 'system_alerts',

            default => 'orders_updates',
        };
    }

    public function isNotificationEnabledForUser(?string $identifier, string $category, string $channel = 'email'): bool
    {
        if (! $identifier) {
            return true;
        }

        $user = null;
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $user = \App\Models\User::whereRaw('LOWER(email) = ?', [strtolower(trim($identifier))])->first();
        } else {
            $cleanPhone = preg_replace('/[^\d+]/', '', $identifier);
            $user = \App\Models\User::where('phone', $identifier)
                ->orWhere('phone', $cleanPhone)
                ->first();
        }

        $defaults = [
            'orders_updates' => ['email' => true, 'sms' => true, 'push' => true],
            'payments_billing' => ['email' => true, 'sms' => true, 'push' => false],
            'account_security' => ['email' => true, 'sms' => true, 'push' => true],
            'gift_cards' => ['email' => true, 'sms' => false, 'push' => true],
            'memberships' => ['email' => true, 'sms' => false, 'push' => true],
            'loyalty_rewards' => ['email' => true, 'sms' => false, 'push' => true],
            'marketing_promotions' => ['email' => true, 'sms' => false, 'push' => true],
            'affiliate_program' => ['email' => true, 'sms' => false, 'push' => true],
            'support_tickets' => ['email' => true, 'sms' => true, 'push' => true],
            'system_alerts' => ['email' => true, 'sms' => false, 'push' => true],
        ];

        if (! $user || empty($user->notification_preferences)) {
            return $defaults[$category][$channel] ?? true;
        }

        $prefs = $user->notification_preferences;

        // Check structured category preferences
        if (isset($prefs['categories'][$category][$channel])) {
            return (bool) $prefs['categories'][$category][$channel];
        }

        // Legacy flat keys fallback
        if ($channel === 'email') {
            if ($category === 'orders_updates' && isset($prefs['emailOrderUpdates'])) return (bool) $prefs['emailOrderUpdates'];
            if ($category === 'marketing_promotions' && isset($prefs['emailPromotions'])) return (bool) $prefs['emailPromotions'];
            if ($category === 'marketing_promotions' && isset($prefs['emailNewsletter'])) return (bool) $prefs['emailNewsletter'];
            if ($category === 'account_security' && isset($prefs['emailAccountActivity'])) return (bool) $prefs['emailAccountActivity'];
        } elseif ($channel === 'sms') {
            if ($category === 'orders_updates' && isset($prefs['smsOrderUpdates'])) return (bool) $prefs['smsOrderUpdates'];
            if ($category === 'marketing_promotions' && isset($prefs['smsPromotions'])) return (bool) $prefs['smsPromotions'];
            if ($category === 'account_security' && isset($prefs['smsSecurityAlerts'])) return (bool) $prefs['smsSecurityAlerts'];
        } elseif ($channel === 'push') {
            if ($category === 'orders_updates' && isset($prefs['pushOrderUpdates'])) return (bool) $prefs['pushOrderUpdates'];
            if ($category === 'payments_billing' && isset($prefs['pushPayments'])) return (bool) $prefs['pushPayments'];
        }

        return $defaults[$category][$channel] ?? true;
    }

    private function sendSmsNotification(string $eventKey, array $data, ?string $phone): void
    {
        if (!$phone) {
            return;
        }

        $category = $this->getEventNotificationCategory($eventKey);
        $customerEmail = $data['customer_email'] ?? $data['email'] ?? null;
        $identifier = $customerEmail ?: $phone;

        if (! $this->isNotificationEnabledForUser($identifier, $category, 'sms')) {
            \Illuminate\Support\Facades\Log::info("SMS notification skipped: customer has disabled SMS notifications for {$category}.", [
                'event_key' => $eventKey,
                'phone' => $phone,
            ]);
            return;
        }

        $message = match ($eventKey) {
            'order_placed' => "Thank you for your order, " . ($data['customer_name'] ?? 'Customer') . "! Your order #" . ($data['order_number'] ?? '') . " of " . ($data['order_total'] ?? '') . " has been placed successfully.",
            'order_shipped' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " has been shipped!" . (($data['tracking_number'] ?? '') !== '' ? " Tracking: " . $data['tracking_number'] : ""),
            'order_out_for_delivery' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " is out for delivery!" . (($data['tracking_number'] ?? '') !== '' ? " Tracking: " . $data['tracking_number'] : ""),
            'order_delivered' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " has been delivered successfully!",
            'order_cancelled' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " has been cancelled.",
            'order_confirmed', 'order_processing', 'order_in_production', 'order_status_changed' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " is now: " . ($data['order_status'] ?? 'updated') . ".",
            'order_proof_required' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", we are preparing the design proof for order #" . ($data['order_number'] ?? '') . ". We will send it to you for approval soon.",
            'order_on_hold' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " is on hold. " . ($data['hold_reason'] ?? ''),
            'order_hold_released' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " is no longer on hold." . (($data['revised_estimate'] ?? '') !== '' ? " New date: " . $data['revised_estimate'] . "." : ""),
            'order_ready_for_pickup' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", your order #" . ($data['order_number'] ?? '') . " is ready for pick up at " . ($data['pickup_location_name'] ?? 'our store') . ".",
            'order_proof_ready' => "Hi " . ($data['customer_name'] ?? 'Customer') . ", the design proof for order #" . ($data['order_number'] ?? '') . " is ready for your review: " . ($data['proof_url'] ?? ''),
            'order_verification_required' => "Action Required: Please complete verification for order #" . ($data['order_number'] ?? '') . " before " . ($data['deadline_date'] ?? 'deadline') . ": " . ($data['verification_url'] ?? ''),
            'dispute_submitted' => "Dispute case #" . ($data['dispute_number'] ?? '') . " for order #" . ($data['order_number'] ?? '') . " has been received and is under review.",
            'dispute_resolved' => "Good news! Dispute #" . ($data['dispute_number'] ?? '') . " for order #" . ($data['order_number'] ?? '') . " has been resolved.",
            default => null,
        };

        if ($message) {
            try {
                $smsService = app(\App\Services\SmsService::class);
                $smsService->sendSms($phone, $message);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Failed to send notification SMS: " . $e->getMessage());
            }
        }
    }
}
