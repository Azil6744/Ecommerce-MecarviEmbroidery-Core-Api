<?php

namespace App\Support;

/**
 * Every automated customer email (and one text message) of the approved notification list.
 *
 * Each template exists twice, once for customer accounts and once for business accounts; both are
 * edited in Admin > Email Notifications. The texts below are only the starting content: once a
 * template is saved in the admin, the saved text is used.
 *
 * Row: event key => [label, subject, message, detail variables, button text, button link variable].
 * Every detail variable becomes its own "Label: value" line, left out of the email when it is empty.
 */
final class EmailCatalog
{
    public const AUDIENCES = ['customer', 'business'];

    public const MODULES = [
        'orders' => 'Orders',
        'memberships' => 'Memberships',
        'gift_cards' => 'Gift Cards',
        'vouchers' => 'Vouchers',
        'affiliates' => 'Affiliates',
        'support_tickets' => 'Support Tickets',
        'disputes' => 'Disputes',
        'downloads' => 'Downloads',
        'vault' => 'Mecarvi Vault',
        'loyalty' => 'Loyalty Program',
        'account' => 'Customer Account',
        'product_reports' => 'Report Product',
        'product_questions' => 'Product Questions',
        'credit_memos' => 'Credit Memos',
        'estimates' => 'Estimates',
        'invoices' => 'Invoices',
        'contracts' => 'Contracts',
    ];

    /** Which "Notification Preferences" switch of the customer each module follows. */
    private const PREFERENCE = [
        'orders' => 'orders_updates',
        'memberships' => 'memberships',
        'gift_cards' => 'gift_cards',
        'vouchers' => 'gift_cards',
        'affiliates' => 'affiliate_program',
        'support_tickets' => 'support_tickets',
        'disputes' => 'support_tickets',
        'downloads' => 'orders_updates',
        'vault' => 'payments_billing',
        'loyalty' => 'loyalty_rewards',
        'account' => 'account_security',
        'product_reports' => 'support_tickets',
        'product_questions' => 'support_tickets',
        'credit_memos' => 'payments_billing',
        'estimates' => 'payments_billing',
        'invoices' => 'payments_billing',
        'contracts' => 'payments_billing',
    ];

    /** The only template of the list that is a text message. */
    public const SMS = ['account_phone_otp'];

    /** One-time codes and password links: hidden in the email log. */
    public const SECRET_VARIABLES = ['verification_code', 'pin_code', 'reset_url', 'recovery_url', 'otp'];

    /** Older event names that now use a template of the list, so one action never sends two emails. */
    public const ALIASES = [
        'customer_refund' => 'order_refunded',
        'customer_cancellation' => 'order_cancelled',
        'customer_order_cancellation' => 'order_cancelled',
        'order_verification' => 'order_verification_required',
        'customer_return_refunded' => 'order_refunded',
        'customer_product_question_reply' => 'customer_product_question',
        'user_registered' => 'account_registered',
        'forgot_password' => 'account_password_reset_requested',
        'change_password_confirmation' => 'account_password_changed',
        'customer_pay_out' => 'affiliate_payout_issued',
        'dispute_awaiting_response' => 'dispute_info_required',
        'dispute_opened' => 'dispute_submitted',
        'affiliate_payout_reversed' => 'affiliate_commission_reversed',
        'customer_membership_ended' => 'customer_membership_expired',
        'customer_membership_restored' => 'customer_membership_reactivated',
        'customer_replacement_withdrawn' => 'customer_replacement_cancelled',
        'customer_replacement_partially_approved' => 'customer_replacement_approved',
        'change_email_confirmation' => 'account_email_updated',
        // One template each now, see resolve().
        'account_2fa_changed' => 'account_2fa_enabled',
        'account_address_changed' => 'account_address_updated',
    ];

    /** Older events that repeat another email, or that the list says must not be emailed. */
    public const NOT_EMAILED = [
        'dispute_under_review',
        'referral_product_commission',
        'customer_referral_commission',
        'wallet_deposit',
        'customer_add_balance',
        'customer_sub_balance',
        'customer_tier_upgradation',
        'customer_replacement_completed',
        'customer_credit_verification',
        'pin_verification',
        // Never sent by any part of the site.
        'bank_credit_supplier', 'customer_membership_salary_change_pending_approval', 'customer_credit_requested',
        'protection_plan_admin_reject', 'protection_plan_admin_accept', 'protection_plan_claim_amount',
        'protection_plan_claim_approved', 'protection_plan_claim_submitted', 'customer_loan_disburse',
        'customer_artisan_commission_withdraw_approved', 'customer_artisan_withdraw_request_cancelled',
        'customer_artisan_withdraw_request', 'customer_due_soon', 'order_declined', 'customer_return_resolved',
    ];

    /** Security and legal emails that a customer cannot switch off in Notification Preferences. */
    private const ALWAYS_SENT_MODULES = ['account', 'contracts', 'invoices', 'credit_memos'];

    private static ?array $cache = null;

    /** @return array<string, array> event key => full definition */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $all = [];
        foreach (self::rows() as $module => $groups) {
            foreach ($groups as $group => $rows) {
                foreach ($rows as $key => $row) {
                    [$label, $subject, $text, $details, $button, $link] = $row + [3 => [], 4 => null, 5 => null];
                    $all[$key] = [
                        'module' => $module,
                        'group' => $group,
                        'label' => $label,
                        'category' => self::MODULES[$module],
                        'channel' => in_array($key, self::SMS, true) ? 'sms' : 'email',
                        'subject' => $subject,
                        'heading' => $label,
                        'text' => $text,
                        'details' => $details,
                        'button_text' => $button,
                        'button_url' => $link ? '{{' . $link . '}}' : null,
                    ];
                }
            }
        }

        return self::$cache = $all;
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    public static function resolve(string $key, array $data = []): string
    {
        if ($key === 'account_2fa_changed' && strtolower((string) ($data['two_factor_status'] ?? '')) === 'disabled') {
            return 'account_2fa_disabled';
        }
        if ($key === 'account_address_changed' && in_array($data['address_action'] ?? '', ['added', 'deleted'], true)) {
            return 'account_address_' . $data['address_action'];
        }

        return self::ALIASES[$key] ?? $key;
    }

    public static function isRetired(string $key): bool
    {
        return in_array($key, self::NOT_EMAILED, true) || (self::resolve($key) !== $key);
    }

    /** The starting content of one template for one audience. */
    public static function content(string $key, string $audience): ?array
    {
        $def = self::all()[$key] ?? null;
        if (! $def) {
            return null;
        }
        if ($design = EmailDesigns::content($key, $audience)) {
            preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', implode(' ', $design), $used);

            return ['name' => $def['label'], 'category' => $def['category']] + $design + [
                'variables' => array_values(array_unique(array_merge(['first_name', 'customer_name', 'business_name', 'customer_email'], $used[1], ['site_name']))),
            ];
        }
        $lines = array_map(fn ($v) => self::label($v) . ': {{' . $v . '}}', $def['details']);
        if ($def['channel'] === 'sms') {
            $body = $def['text'];
        } else {
            $greeting = $audience === 'business' ? 'Hello {{business_name}},' : 'Hi {{customer_name}},';
            $body = implode("\n\n", array_filter([$greeting, $def['text'], implode("\n", $lines)]));
        }
        $used = [];
        preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', implode(' ', [$def['subject'], $body, (string) $def['button_url']]), $used);

        return [
            'name' => $def['label'],
            'subject' => $def['subject'],
            'category' => $def['category'],
            'heading' => $def['heading'],
            'body_text' => $body,
            'button_text' => $def['button_text'],
            'button_url' => $def['button_url'],
            'variables' => array_values(array_unique(array_merge(['customer_name', 'business_name', 'customer_email'], $used[1], ['site_name']))),
        ];
    }

    public static function preferenceFor(string $key): ?string
    {
        $module = self::all()[$key]['module'] ?? null;

        return $module ? self::PREFERENCE[$module] : null;
    }

    public static function alwaysSent(string $key): bool
    {
        return in_array(self::all()[$key]['module'] ?? '', self::ALWAYS_SENT_MODULES, true);
    }

    private static function label(string $variable): string
    {
        return [
            'gift_card_code' => 'Gift card',
            'voucher_code' => 'Voucher code',
            'uses_left' => 'Uses left',
            'ip_address' => 'IP address',
            'rma_number' => 'RMA number',
            'date' => 'Date',
        ][$variable] ?? ucfirst(str_replace('_', ' ', $variable));
    }

    private static function rows(): array
    {
        return [
            'orders' => [
                'Order Confirmation & Verification' => [
                    'order_placed' => ['Order Confirmation', 'Order {{order_number}} is confirmed', 'Thank you for your order. We have received it and will keep you updated as it moves along.', ['order_number', 'order_date', 'order_total', 'fulfillment_method'], 'View Order', 'order_url'],
                    'order_verification_required' => ['Order Verification Required', 'Action needed: verify order {{order_number}}', 'Before we can continue with your order, we need to verify it. {{verification_reason}}', ['order_number', 'required_documents', 'deadline_date'], 'Verify Order', 'verification_url'],
                    'order_verification_reminder' => ['Order Verification Reminder', 'Reminder: order {{order_number}} is waiting for verification', 'We are still waiting for the documents needed to verify your order. The order stays on hold until we receive them.', ['order_number', 'required_documents', 'deadline_date'], 'Verify Order', 'verification_url'],
                    'order_verification_more_info' => ['Order Verification – Additional Information Required', 'More information needed for order {{order_number}}', 'We reviewed what you sent and need more information to finish verifying your order. {{notes}}', ['order_number', 'required_documents', 'deadline_date'], 'Add Information', 'verification_url'],
                    'order_verification_approved' => ['Order Verification Approved', 'Order {{order_number}} is verified', 'Thank you. Your order has been verified and will now continue.', ['order_number'], 'View Order', 'order_url'],
                    'order_verification_declined' => ['Order Verification Declined', 'We could not verify order {{order_number}}', 'We were not able to verify your order.', ['order_number', 'decline_reason'], 'View Details', 'verification_url'],
                    'order_verification_expired' => ['Order Verification Deadline Expired', 'The verification deadline for order {{order_number}} has passed', 'We did not receive the documents in time. Your order stays on hold. Please contact us so we can help.', ['order_number', 'deadline_date'], 'View Order', 'order_url'],
                    'order_on_hold' => ['Order On Hold', 'Order {{order_number}} is on hold', 'Your order is on hold for now. We will let you know as soon as it continues.', ['order_number', 'hold_reason'], 'View Order', 'order_url'],
                    'order_hold_released' => ['Order Hold Released', 'Order {{order_number}} is no longer on hold', 'Your order is no longer on hold and continues.', ['order_number', 'hold_released_at', 'revised_estimate'], 'View Order', 'order_url'],
                ],
                'Order Proof & Artwork' => [
                    'order_artwork_required' => ['Artwork Required', 'Artwork needed for order {{order_number}}', 'We need your artwork or logo file before we can start on your order.', ['order_number', 'artwork_notes'], 'Send Artwork', 'order_url'],
                    'order_proof_ready' => ['Order Proof Ready for Approval', 'Your proof for order {{order_number}} is ready', 'Your design proof is ready. Please check it and approve it, or tell us what to change. {{comment_text}}', ['order_number', 'proof_title', 'proof_version', 'response_due_date'], 'Review Proof', 'proof_url'],
                    'order_proof_reminder' => ['Order Proof Approval Reminder', 'Reminder: approve the proof for order {{order_number}}', 'Your design proof is still waiting for your approval. Production starts once you approve it.', ['order_number', 'proof_title', 'proof_version', 'response_due_date'], 'Review Proof', 'proof_url'],
                    'order_proof_expired' => ['Order Proof Approval Deadline Expired', 'The proof deadline for order {{order_number}} has passed', 'We did not receive your answer on the design proof in time. Your order is waiting; please contact us or review the proof so we can continue.', ['order_number', 'proof_title', 'proof_version', 'response_due_date'], 'Review Proof', 'proof_url'],
                    'order_proof_revised' => ['Revised Order Proof Ready for Approval', 'A revised proof for order {{order_number}} is ready', 'We updated your design proof. Please check the new version and approve it, or tell us what to change. {{comment_text}}', ['order_number', 'proof_title', 'proof_version', 'response_due_date'], 'Review Revised Proof', 'proof_url'],
                ],
                'Order Production' => [
                    'order_in_production' => ['Order Production Started', 'Your order {{order_number}} is in production', 'Production has started on your order.', ['order_number', 'production_started', 'production_estimate'], 'View Order', 'order_url'],
                    'order_production_completed' => ['Order Production Completed', 'Your order {{order_number}} has completed production', 'Your order has completed production and is moving to the next step.', ['order_number', 'production_completed', 'fulfillment_method'], 'View Order', 'order_url'],
                    'order_delayed' => ['Order Production Delayed', 'Production of order {{order_number}} is delayed', 'Production of your order is taking longer than planned. We are sorry for the delay.', ['order_number', 'delay_reason', 'estimated_delivery'], 'View Order', 'order_url'],
                ],
                'Order Shipping & Delivery' => [
                    'order_shipped' => ['Order Shipped', 'Order {{order_number}} has shipped', 'Good news: your order is on its way.', ['order_number', 'carrier', 'tracking_number', 'estimated_delivery'], 'Track Order', 'track_url'],
                    'order_out_for_delivery' => ['Order Out for Delivery', 'Order {{order_number}} is out for delivery', 'Your order is out for delivery and should arrive today.', ['order_number', 'carrier', 'tracking_number'], 'Track Order', 'track_url'],
                    'order_delivered' => ['Order Delivered', 'Order {{order_number}} was delivered', 'Your order has been delivered. We hope you enjoy it.', ['order_number', 'delivered_at'], 'View Order', 'order_url'],
                    'order_delivery_delayed' => ['Order Delivery Delayed', 'Delivery of order {{order_number}} is delayed', 'Your order will arrive later than planned. We are sorry for the delay.', ['order_number', 'carrier', 'tracking_number', 'estimated_delivery', 'delay_reason'], 'Track Order', 'track_url'],
                    'order_delivery_failed' => ['Unable to Deliver Order', 'We could not deliver order {{order_number}}', 'The delivery of your order did not succeed. Please check your delivery details or contact us so we can try again.', ['order_number', 'carrier', 'tracking_number', 'reason'], 'View Order', 'order_url'],
                    'order_returning_to_sender' => ['Order Returning to Sender', 'Order {{order_number}} is returning to us', 'Your order could not be delivered and is on its way back to us.', ['order_number', 'carrier', 'tracking_number', 'reason'], 'View Order', 'order_url'],
                    'order_returned_to_sender' => ['Order Returned to Sender', 'Order {{order_number}} was returned to us', 'Your returned order has been received back by us.', ['order_number', 'carrier', 'tracking_number'], 'View Order', 'order_url'],
                ],
                'Order Pickup' => [
                    'order_ready_for_pickup' => ['Order Ready for Pickup', 'Order {{order_number}} is ready for pickup', 'Your order is ready. Please bring your order number and a photo ID.', ['order_number', 'pickup_location_name', 'pickup_address', 'pickup_hours'], 'View Pickup Details', 'order_url'],
                    'order_pickup_reminder' => ['Order Pickup Reminder', 'Reminder: order {{order_number}} is ready for pickup', 'Your order is still waiting for you at the store.', ['order_number', 'pickup_location_name', 'pickup_address', 'pickup_hours'], 'View Pickup Details', 'order_url'],
                    'order_pickup_overdue' => ['Order Pickup Overdue', 'Order {{order_number}} has not been picked up', 'Your order has been ready for some time and has not been picked up. Please collect it soon or contact us.', ['order_number', 'ready_since', 'pickup_location_name', 'pickup_address', 'pickup_hours'], 'View Pickup Details', 'order_url'],
                    'order_picked_up' => ['Order Picked Up', 'Order {{order_number}} was picked up', 'Your order has been picked up. Thank you for shopping with us.', ['order_number', 'picked_up_at', 'pickup_location_name'], 'View Order', 'order_url'],
                ],
                'Order Cancellations' => [
                    'order_cancellation_requested' => ['Order Cancellation Request Successfully Submitted', 'We received your request to cancel order {{order_number}}', 'We received your cancellation request and will review it. We will email you our decision.', ['order_number', 'cancellation_reason'], 'View Order', 'order_url'],
                    'order_cancellation_approved' => ['Order Cancellation Request Approved', 'Your request to cancel order {{order_number}} was approved', 'Your cancellation request was approved and the order has been cancelled.', ['order_number', 'cancellation_reason', 'refund_amount', 'refund_method'], 'View Order', 'order_url'],
                    'order_cancellation_rejected' => ['Order Cancellation Request Denied', 'Your request to cancel order {{order_number}} was denied', 'We could not approve your cancellation request. Your order continues as planned.', ['order_number', 'reason'], 'View Order', 'order_url'],
                    'order_cancelled' => ['Order Cancelled', 'Order {{order_number}} was cancelled', 'Your order has been cancelled.', ['order_number', 'cancellation_reason', 'refund_amount', 'refund_method'], 'View Order', 'order_url'],
                ],
                'Order Returns' => [
                    'customer_return_submitted' => ['Order Return Request Successfully Submitted', 'We received your return request {{return_number}}', 'We received your return request and will review it. Please keep the items until we email you our decision.', ['return_number', 'order_number'], 'View Return', 'return_url'],
                    'customer_return_approved' => ['Order Return Request Approved', 'Your return {{return_number}} was approved', '{{message}}', ['return_number', 'order_number', 'rma_number', 'return_deadline'], 'View Return Instructions', 'return_url'],
                    'customer_return_declined' => ['Order Return Request Denied', 'Your return request {{return_number}} was denied', '{{message}}', ['return_number', 'order_number'], 'View Return', 'return_url'],
                    'customer_return_deadline_reminder' => ['Order Return Deadline Reminder', 'Send back your return {{return_number}} by {{return_deadline}}', 'We have not received your return yet. Please send the items back before the deadline.', ['return_number', 'order_number', 'rma_number', 'return_deadline'], 'View Return Instructions', 'return_url'],
                    'customer_return_deadline_expired' => ['Order Return Deadline Expired', 'The deadline for return {{return_number}} has passed', 'We did not receive your return in time. Please contact us if you already sent it.', ['return_number', 'order_number', 'return_deadline'], 'View Return', 'return_url'],
                    'customer_return_item_received' => ['Order Return Received', 'We received your return {{return_number}}', 'Your returned items arrived. We will check them and then finish your request.', ['return_number', 'order_number'], 'View Return', 'return_url'],
                    'customer_return_cancelled' => ['Order Return Cancelled', 'Your return {{return_number}} was cancelled', 'Your return has been cancelled. {{message}}', ['return_number', 'order_number'], 'View Return', 'return_url'],
                    'customer_return_completed' => ['Order Return Completed', 'Your return {{return_number}} is complete', 'Your return is complete. {{message}}', ['return_number', 'order_number'], 'View Return', 'return_url'],
                ],
                'Order Replacements' => [
                    'customer_replacement_submitted' => ['Order Replacement Request Successfully Submitted', 'We received your replacement request {{request_number}}', 'We received your replacement request and will review it.', ['request_number', 'order_number'], 'View Replacement', 'replacement_url'],
                    'customer_replacement_approved' => ['Order Replacement Request Approved', 'Your replacement {{request_number}} was approved', '{{message}}', ['request_number', 'order_number'], 'View Replacement', 'replacement_url'],
                    'customer_replacement_declined' => ['Order Replacement Request Denied', 'Your replacement request {{request_number}} was denied', '{{message}}', ['request_number', 'order_number'], 'View Replacement', 'replacement_url'],
                    'customer_replacement_ready_for_pickup' => ['Replacement Ready for Pickup', 'Your replacement {{request_number}} is ready for pickup', 'Your replacement is ready to be collected.', ['request_number', 'order_number', 'pickup_location_name', 'pickup_address', 'pickup_hours'], 'View Pickup Details', 'replacement_url'],
                    'customer_replacement_shipped' => ['Replacement Shipped', 'Your replacement {{request_number}} has shipped', 'Your replacement is on its way.', ['request_number', 'order_number', 'carrier', 'tracking_number'], 'Track Replacement', 'replacement_url'],
                    'customer_replacement_out_for_delivery' => ['Replacement Out for Delivery', 'Your replacement {{request_number}} is out for delivery', 'Your replacement is out for delivery and should arrive today.', ['request_number', 'order_number', 'carrier', 'tracking_number'], 'Track Replacement', 'replacement_url'],
                    'customer_replacement_delivered' => ['Replacement Delivered', 'Your replacement {{request_number}} was delivered', 'Your replacement has been delivered. We hope everything is right this time.', ['request_number', 'order_number'], 'View Replacement', 'replacement_url'],
                    'customer_replacement_picked_up' => ['Replacement Picked Up', 'Your replacement {{request_number}} was picked up', 'Your replacement has been picked up. Thank you.', ['request_number', 'order_number'], 'View Replacement', 'replacement_url'],
                    'customer_replacement_cancelled' => ['Replacement Cancelled', 'Your replacement {{request_number}} was cancelled', 'Your replacement has been cancelled. {{message}}', ['request_number', 'order_number'], 'View Replacement', 'replacement_url'],
                ],
                'Order Refunds' => [
                    'order_refunded' => ['Order Refund Issued', 'Your refund for order {{order_number}}', 'We issued your refund. Depending on your bank, it can take a few business days to appear.', ['order_number', 'return_number', 'amount', 'refund_method', 'refund_date'], 'View Refund', 'refund_url'],
                    'order_refund_failed' => ['Order Refund Failed', 'We could not send your refund for order {{order_number}}', 'We tried to send your refund, but it did not go through. Our team is working on it; please contact us if your payment details have changed.', ['order_number', 'return_number', 'amount', 'refund_method'], 'View Refund', 'refund_url'],
                ],
                'Customer-Supplied Items (Order Intake)' => [
                    'intake_drop_off' => ['Customer Items Drop-Off Confirmation', 'We received your items for order {{order_number}}', 'Thank you for dropping off your items. This is your receipt.', ['order_number', 'order_type', 'date', 'received_by', 'items_received', 'item_list', 'planned_pickup_date'], null, null],
                    'intake_pick_up' => ['Customer Items Pickup Confirmation', 'Your items for order {{order_number}} were picked up', 'Your items have been picked up. This is your receipt.', ['order_number', 'order_type', 'date', 'handed_over_by', 'items_picked_up', 'item_list'], null, null],
                ],
                'Customer Feedback' => [
                    'order_review_request' => ['Order Review Request', 'How was order {{order_number}}?', 'We hope you like your order. Would you take a minute to review it? Your feedback helps us and other customers.', ['order_number', 'product_name'], 'Write a Review', 'review_url'],
                    'review_submitted' => ['Review Submitted Confirmation', 'Thank you for your review', 'Thank you for your review of {{product_name}}.', ['product_name', 'rating', 'points_earned', 'coupon_code'], 'Shop Now', 'shop_url'],
                ],
            ],

            'memberships' => [
                'Membership' => [
                    'customer_membership_subscription' => ['Membership Confirmation & Activation', 'Your {{membership_plan}} membership is active', 'Welcome! Your membership is active and your benefits are ready to use.', ['membership_plan', 'amount', 'billing_cycle', 'next_billing_date'], 'View Membership', 'membership_url'],
                    'customer_membership_renewal_reminder' => ['Membership Renewal Reminder', 'Your {{membership_plan}} membership renews soon', 'Your membership will renew automatically. There is nothing you need to do.', ['membership_plan', 'amount_due', 'next_billing_date'], 'Manage Membership', 'membership_url'],
                    'customer_membership_subscription_renew' => ['Membership Successfully Renewed', 'Your {{membership_plan}} membership was renewed', 'Your membership was renewed and your benefits continue.', ['membership_plan', 'amount', 'next_billing_date'], 'View Membership', 'membership_url'],
                    'customer_membership_payment_failed' => ['Membership Renewal Payment Failed', 'The payment for your {{membership_plan}} membership failed', 'We could not charge your payment method for your membership. {{grace_notice}}', ['membership_plan', 'amount_due', 'date'], 'Update Payment Method', 'membership_url'],
                    'customer_membership_payment_method_required' => ['Membership Payment Method Update Required', 'Update the payment method for your {{membership_plan}} membership', 'The payment method saved for your membership has expired or can no longer be used. Please update it to keep your benefits.', ['membership_plan', 'payment_method', 'next_billing_date'], 'Update Payment Method', 'membership_url'],
                    'customer_membership_upgraded' => ['Membership Upgrade Confirmation', 'You are now on {{new_plan}}', 'Your membership was upgraded.', ['previous_plan', 'new_plan', 'amount', 'effective_date'], 'View Membership', 'membership_url'],
                    'customer_membership_downgraded' => ['Membership Downgrade Confirmation', 'Your membership changed to {{new_plan}}', 'Your membership was downgraded.', ['previous_plan', 'new_plan', 'amount', 'effective_date'], 'View Membership', 'membership_url'],
                    'customer_membership_expire' => ['Membership Expiration Reminder', 'Your {{membership_plan}} membership ends on {{expiry_date}}', 'Your membership is not set to renew and will end soon. Renew it to keep your benefits.', ['membership_plan', 'expiry_date'], 'Renew Membership', 'membership_url'],
                    'customer_membership_expired' => ['Membership Expired', 'Your {{membership_plan}} membership has ended', 'Your membership has ended and its benefits are no longer active. You can join again at any time.', ['membership_plan', 'expiry_date'], 'Renew Membership', 'membership_url'],
                    'customer_membership_cancelled' => ['Membership Cancellation Confirmation', 'Your {{membership_plan}} membership was cancelled', 'Your membership has been cancelled.', ['membership_plan', 'effective_date', 'access_until', 'reason'], 'View Membership', 'membership_url'],
                    'customer_membership_suspended' => ['Membership Suspended', 'Your {{membership_plan}} membership is suspended', 'Your membership has been suspended and its benefits are not available for now.', ['membership_plan', 'reason', 'effective_date'], 'Contact Support', 'support_url'],
                    'customer_membership_reactivated' => ['Membership Reactivated', 'Your {{membership_plan}} membership is active again', 'Your membership is active again and your benefits are back.', ['membership_plan', 'effective_date', 'next_billing_date'], 'View Membership', 'membership_url'],
                    'customer_membership_refund' => ['Membership Refund Issued', 'Your membership refund', 'We issued a refund for your membership.', ['membership_plan', 'refund_amount', 'refund_method', 'reason', 'date'], 'View Membership', 'membership_url'],
                    'membership_plan_changes' => ['Membership Plan Changes Notification', 'Changes to your {{membership_plan}} membership', 'We are changing the membership plan you are on. Please read the changes below.', ['membership_plan', 'changes', 'effective_date'], 'View Membership', 'membership_url'],
                ],
            ],

            'gift_cards' => [
                'Gift Cards' => [
                    'gift_card_purchased' => ['Gift Card Purchase Confirmation', 'Your gift card purchase', 'Thank you for buying a gift card. We received your order.', ['order_number', 'amount', 'recipient_name', 'recipient_email', 'delivery_date'], 'View Gift Cards', 'gift_card_url'],
                    'gift_card_issued' => ['Gift Card Received (Recipient)', 'You received a gift card', 'You received a gift card. {{message}}', ['sender_name', 'gift_card_code', 'gift_card_balance', 'expiry_date'], 'Use Gift Card', 'gift_card_url'],
                    'gift_card_delivered' => ['Gift Card Delivery Confirmation (Purchaser)', 'Your gift card was delivered to {{recipient_name}}', 'Your gift card was sent to the recipient.', ['recipient_name', 'recipient_email', 'amount', 'date'], 'View Gift Cards', 'gift_card_url'],
                    'gift_card_delivery_failed' => ['Gift Card Delivery Failed', 'We could not deliver your gift card', 'We could not send your gift card to the recipient. Please check the email address or contact us.', ['recipient_name', 'recipient_email', 'amount'], 'View Gift Cards', 'gift_card_url'],
                    'gift_card_redeemed' => ['Gift Card Redemption Confirmation', 'Your gift card was used', 'Your gift card was used for a payment.', ['gift_card_number', 'redeemed_amount', 'remaining_balance', 'order_number', 'date'], 'View Gift Cards', 'gift_card_url'],
                    'gift_card_balance_adjusted' => ['Gift Card Balance Adjustment', 'Your gift card balance changed', 'The balance of your gift card was adjusted.', ['gift_card_number', 'adjustment_amount', 'remaining_balance', 'reason', 'date'], 'View Gift Cards', 'gift_card_url'],
                    'gift_card_expiring' => ['Gift Card Expiration Reminder', 'Your gift card expires on {{expiry_date}}', 'Your gift card still has a balance. Use it before it expires.', ['gift_card_number', 'remaining_balance', 'expiry_date'], 'Use Gift Card', 'gift_card_url'],
                    'gift_card_expired' => ['Gift Card Expired', 'Your gift card has expired', 'Your gift card has expired and can no longer be used.', ['gift_card_number', 'expired_balance', 'expiry_date'], 'View Gift Cards', 'gift_card_url'],
                    'gift_card_suspended' => ['Gift Card Suspended', 'Your gift card is suspended', 'Your gift card has been suspended and cannot be used for now.', ['gift_card_number', 'remaining_balance', 'reason'], 'Contact Support', 'support_url'],
                    'gift_card_reactivated' => ['Gift Card Reactivated', 'Your gift card is active again', 'Your gift card is active again and ready to use.', ['gift_card_number', 'remaining_balance', 'expiry_date'], 'Use Gift Card', 'gift_card_url'],
                    'gift_card_voided' => ['Gift Card Cancelled / Voided', 'Your gift card was cancelled', 'Your gift card was cancelled and can no longer be used.', ['gift_card_number', 'amount', 'reason'], 'Contact Support', 'support_url'],
                    'gift_card_refunded' => ['Gift Card Refund Issued', 'Your gift card refund', 'We issued a refund for your gift card purchase.', ['order_number', 'refund_amount', 'refund_method', 'reason', 'date'], 'View Gift Cards', 'gift_card_url'],
                ],
            ],

            'vouchers' => [
                'Vouchers' => [
                    'voucher_issued' => ['Voucher Issued', 'You received a voucher for {{voucher_amount}}', 'We issued a voucher for you. Enter the code at checkout to use it.', ['voucher_code', 'voucher_amount', 'usage_type', 'uses_left', 'expiry_date'], 'View Voucher', 'voucher_url'],
                    'voucher_redeemed' => ['Voucher Redemption Confirmation', 'Your voucher {{voucher_code}} was used', 'Your voucher was used for an order.', ['voucher_code', 'redeemed_amount', 'order_number', 'remaining_balance', 'uses_left', 'date'], 'View Voucher', 'voucher_url'],
                    'voucher_redemption_reversed' => ['Voucher Redemption Reversed', 'The use of voucher {{voucher_code}} was reversed', 'The amount was put back on your voucher.', ['voucher_code', 'restored_amount', 'order_number', 'remaining_balance', 'uses_left', 'reason'], 'View Voucher', 'voucher_url'],
                    'voucher_expiring' => ['Voucher Expiration Reminder', 'Your voucher {{voucher_code}} expires on {{expiry_date}}', 'Your voucher still has a balance. Use it before it expires.', ['voucher_code', 'remaining_balance', 'uses_left', 'expiry_date'], 'Use Voucher', 'voucher_url'],
                    'voucher_expired' => ['Voucher Expired', 'Your voucher {{voucher_code}} has expired', 'Your voucher has expired and can no longer be used.', ['voucher_code', 'expired_balance', 'expiry_date'], 'View Vouchers', 'voucher_url'],
                    'voucher_suspended' => ['Voucher Suspended', 'Your voucher {{voucher_code}} is suspended', 'Your voucher has been suspended and cannot be used for now.', ['voucher_code', 'remaining_balance', 'reason'], 'Contact Support', 'support_url'],
                    'voucher_reactivated' => ['Voucher Reactivated', 'Your voucher {{voucher_code}} is active again', 'Your voucher is active again and ready to use.', ['voucher_code', 'remaining_balance', 'uses_left', 'expiry_date'], 'Use Voucher', 'voucher_url'],
                    'voucher_reissued' => ['Voucher Reissued', 'We issued a new voucher for you', 'We issued a new voucher in place of one you used before.', ['voucher_code', 'voucher_amount', 'previous_voucher', 'expiry_date'], 'View Voucher', 'voucher_url'],
                    'voucher_extended' => ['Voucher Expiration Date Extended', 'You have more time to use voucher {{voucher_code}}', 'We extended the expiration date of your voucher.', ['voucher_code', 'remaining_balance', 'previous_expiry_date', 'expiry_date'], 'Use Voucher', 'voucher_url'],
                    'voucher_voided' => ['Voucher Cancelled / Voided', 'Your voucher {{voucher_code}} was cancelled', 'Your voucher was cancelled and can no longer be used.', ['voucher_code', 'reason'], 'Contact Support', 'support_url'],
                ],
            ],

            'affiliates' => [
                'Affiliate Account' => [
                    'affiliate_enrolled' => ['Affiliate Enrollment Confirmation', 'Welcome to the affiliate program', 'You are now part of our affiliate program. Share your link to start earning.', ['affiliate_code', 'referral_link'], 'Open Affiliate Dashboard', 'affiliate_url'],
                    'affiliate_suspended' => ['Affiliate Account Suspended', 'Your affiliate account is suspended', 'Your affiliate account has been suspended. You cannot earn commissions for now.', ['affiliate_code', 'reason'], 'Contact Support', 'support_url'],
                    'affiliate_reactivated' => ['Affiliate Account Reactivated', 'Your affiliate account is active again', 'Your affiliate account is active again and you can earn commissions.', ['affiliate_code'], 'Open Affiliate Dashboard', 'affiliate_url'],
                    'affiliate_terminated' => ['Affiliate Account Terminated', 'Your affiliate account was closed', 'Your affiliate account has been terminated.', ['affiliate_code', 'reason'], 'Contact Support', 'support_url'],
                ],
                'Affiliate Commissions' => [
                    'affiliate_commission_approved' => ['Affiliate Commission Approved', 'Your commission of {{commission_amount}} was approved', 'One of your commissions was approved.', ['commission_reference', 'commission_amount', 'order_number', 'date'], 'View Commissions', 'affiliate_url'],
                    'affiliate_commission_denied' => ['Affiliate Commission Denied', 'A commission was not approved', 'One of your commissions was not approved.', ['commission_reference', 'commission_amount', 'order_number', 'reason'], 'View Commissions', 'affiliate_url'],
                    'affiliate_commission_reversed' => ['Affiliate Commission Reversed', 'A commission was reversed', 'One of your commissions was reversed.', ['commission_reference', 'reversed_amount', 'order_number', 'reason'], 'View Commissions', 'affiliate_url'],
                ],
                'Affiliate Payouts' => [
                    'affiliate_payout_requested' => ['Affiliate Payout Request Successfully Submitted', 'We received your payout request {{payout_id}}', 'We received your payout request and will review it.', ['payout_id', 'amount', 'payout_method', 'date'], 'View Payouts', 'affiliate_url'],
                    'affiliate_payout_approved' => ['Affiliate Payout Request Approved', 'Your payout {{payout_id}} was approved', 'Your payout request was approved. We will send the money next.', ['payout_id', 'amount', 'payout_method', 'scheduled_date'], 'View Payouts', 'affiliate_url'],
                    'affiliate_payout_denied' => ['Affiliate Payout Request Denied', 'Your payout request {{payout_id}} was denied', 'We could not approve your payout request. The amount is back in your affiliate balance.', ['payout_id', 'amount', 'reason'], 'View Payouts', 'affiliate_url'],
                    'affiliate_payout_cancelled' => ['Affiliate Payout Cancelled', 'Your payout {{payout_id}} was cancelled', 'Your payout was cancelled.', ['payout_id', 'amount', 'reason'], 'View Payouts', 'affiliate_url'],
                    'affiliate_payout_issued' => ['Affiliate Payout Successfully Issued', 'Your payout of {{amount}} was sent', 'We sent your affiliate payout.', ['payout_id', 'amount', 'payout_method', 'reference_number', 'date'], 'View Payouts', 'affiliate_url'],
                    'affiliate_payout_failed' => ['Affiliate Payout Failed', 'Your payout {{payout_id}} failed', 'We could not send your payout. Please check your payout details.', ['payout_id', 'amount', 'payout_method', 'reason'], 'Check Payout Details', 'affiliate_url'],
                    'affiliate_payout_info_required' => ['Affiliate Payout Information Update Required', 'Please update your payout information', 'We need your payout information before we can pay your commissions.', ['amount'], 'Update Payout Information', 'affiliate_url'],
                ],
                'Affiliate Program Updates' => [
                    'affiliate_program_changes' => ['Affiliate Program Changes Notification', 'Changes to the affiliate program', 'We are changing our affiliate program. Please read the changes below.', ['changes', 'effective_date'], 'Open Affiliate Dashboard', 'affiliate_url'],
                ],
            ],

            'support_tickets' => [
                'Support Tickets' => [
                    'ticket_created' => ['Support Ticket Successfully Created', 'We received your support ticket {{ticket_number}}', 'We received your support ticket and will answer as soon as we can.', ['ticket_number', 'ticket_subject', 'ticket_category', 'date'], 'View Ticket', 'ticket_url'],
                    'ticket_response' => ['New Response Received', 'New reply to your ticket {{ticket_number}}', "Our support team replied to your ticket:\n\n{{response}}", ['ticket_number', 'ticket_subject', 'ticket_category'], 'View & Reply', 'ticket_url'],
                    'ticket_info_required' => ['Additional Information Required', 'We need more information for ticket {{ticket_number}}', 'We need more information from you to continue with your ticket. {{response}}', ['ticket_number', 'ticket_subject', 'ticket_category'], 'Reply', 'ticket_url'],
                    'ticket_response_reminder' => ['Support Ticket Response Reminder', 'Reminder: ticket {{ticket_number}} is waiting for your reply', 'We are still waiting for your reply so we can continue with your ticket.', ['ticket_number', 'ticket_subject', 'ticket_category'], 'Reply', 'ticket_url'],
                    'ticket_resolved' => ['Support Ticket Resolved', 'Your ticket {{ticket_number}} is resolved', 'Your support ticket was marked as resolved. Reply to it if you still need help.', ['ticket_number', 'ticket_subject', 'ticket_category', 'date'], 'View Ticket', 'ticket_url'],
                    'ticket_closed' => ['Support Ticket Closed', 'Your ticket {{ticket_number}} is closed', 'Your support ticket is now closed.', ['ticket_number', 'ticket_subject', 'ticket_category', 'date'], 'View Ticket', 'ticket_url'],
                    'ticket_reopened' => ['Support Ticket Reopened', 'Your ticket {{ticket_number}} was reopened', 'Your support ticket is open again and our team will continue with it.', ['ticket_number', 'ticket_subject', 'ticket_category', 'date'], 'View Ticket', 'ticket_url'],
                    'ticket_escalated' => ['Support Ticket Escalated', 'Your ticket {{ticket_number}} was escalated', 'Your support ticket was passed to a senior member of our team, who will look into it.', ['ticket_number', 'ticket_subject', 'ticket_category', 'date'], 'View Ticket', 'ticket_url'],
                ],
            ],

            'disputes' => [
                'Disputes' => [
                    'dispute_submitted' => ['Dispute Successfully Submitted', 'We received your dispute {{dispute_number}}', 'We received your dispute and will review it.', ['dispute_number', 'dispute_type', 'order_number', 'amount', 'date'], 'View Dispute', 'dispute_url'],
                    'dispute_response' => ['New Dispute Response Received', 'New reply to your dispute {{dispute_number}}', "Our team replied to your dispute:\n\n{{response}}", ['dispute_number', 'dispute_type', 'order_number'], 'View & Respond', 'dispute_url'],
                    'dispute_info_required' => ['Additional Dispute Information Required', 'We need more information for dispute {{dispute_number}}', 'We need more information from you to continue with your dispute. {{notes}}', ['dispute_number', 'dispute_type', 'order_number', 'response_deadline'], 'Respond', 'dispute_url'],
                    'dispute_response_reminder' => ['Dispute Response Deadline Reminder', 'Reminder: dispute {{dispute_number}} is waiting for your answer', 'We are still waiting for your answer. Please respond before the deadline.', ['dispute_number', 'dispute_type', 'order_number', 'response_deadline'], 'Respond', 'dispute_url'],
                    'dispute_resolved' => ['Dispute Resolution Issued', 'A decision was made on dispute {{dispute_number}}', 'We finished reviewing your dispute. {{resolution_notes}}', ['dispute_number', 'dispute_type', 'order_number', 'resolution', 'resolution_amount', 'refund_method', 'date'], 'View Resolution', 'dispute_url'],
                    'dispute_denied' => ['Dispute Denied', 'Your dispute {{dispute_number}} was denied', 'We reviewed your dispute and could not approve it. {{resolution_notes}}', ['dispute_number', 'dispute_type', 'order_number', 'date'], 'View Dispute', 'dispute_url'],
                    'dispute_cancelled' => ['Dispute Withdrawn / Cancelled', 'Your dispute {{dispute_number}} was cancelled', 'Your dispute was withdrawn or cancelled. No further action is needed.', ['dispute_number', 'dispute_type', 'order_number', 'date'], 'View Dispute', 'dispute_url'],
                    'dispute_closed' => ['Dispute Closed', 'Your dispute {{dispute_number}} is closed', 'Your dispute is now closed.', ['dispute_number', 'dispute_type', 'order_number', 'date'], 'View Dispute', 'dispute_url'],
                    'dispute_reopened' => ['Dispute Reopened', 'Your dispute {{dispute_number}} was reopened', 'Your dispute is open again and our team will continue with it.', ['dispute_number', 'dispute_type', 'order_number', 'date'], 'View Dispute', 'dispute_url'],
                    'dispute_escalated' => ['Dispute Escalated', 'Your dispute {{dispute_number}} was escalated', 'Your dispute was passed to a senior member of our team for review.', ['dispute_number', 'dispute_type', 'order_number', 'date'], 'View Dispute', 'dispute_url'],
                ],
            ],

            'downloads' => [
                'Downloads' => [
                    'download_ready' => ['Download Ready', 'Your file is ready to download', 'A file is ready for you in your account.', ['file_name', 'order_number', 'expiry_date'], 'Download File', 'download_url'],
                    'download_updated' => ['Updated / Revised Download File Available', 'An updated file is ready to download', 'We replaced one of your files with a new version.', ['file_name', 'order_number', 'expiry_date'], 'Download File', 'download_url'],
                    'download_expiring' => ['Download Access Expiration Reminder', 'Your download expires on {{expiry_date}}', 'Your access to this file ends soon. Download it before then.', ['file_name', 'order_number', 'expiry_date'], 'Download File', 'download_url'],
                    'download_expired' => ['Download Access Expired', 'Your download has expired', 'Your access to this file has ended. Contact us if you still need it.', ['file_name', 'order_number', 'expiry_date'], 'View Downloads', 'download_url'],
                ],
            ],

            'vault' => [
                'Mecarvi Vault' => [
                    'vault_opened' => ['Welcome to Your Mecarvi Vault', 'Your Mecarvi Vault is open and active', 'Your Mecarvi Vault was opened with your new account.', ['vault_number', 'opened_date'], 'View Mecarvi Vault', 'vault_url'],
                    'vault_closed' => ['Mecarvi Vault Closed', 'Your Mecarvi Vault has been closed', 'Your Mecarvi Vault was permanently closed.', ['vault_number', 'reason', 'closed_date'], 'Contact Support', 'support_url'],
                    'vault_disabled' => ['Mecarvi Vault Disabled', 'Your Mecarvi Vault is disabled', 'Your Mecarvi Vault was disabled. You cannot use its balance for now.', ['vault_number', 'reason', 'date'], 'View Mecarvi Vault', 'vault_url'],
                    'vault_enabled' => ['Mecarvi Vault Re-enabled', 'Your Mecarvi Vault is active again', 'Your Mecarvi Vault is active again and ready to use.', ['vault_number', 'date'], 'View Mecarvi Vault', 'vault_url'],
                ],
                'Mecarvi Cash' => [
                    'cash_credited' => ['Mecarvi Cash Credited', '{{amount}} Mecarvi Cash was added', 'Mecarvi Cash was added to your Vault.', self::VAULT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'cash_redeemed' => ['Mecarvi Cash Redeemed', 'You used {{amount}} Mecarvi Cash', 'You paid with Mecarvi Cash.', self::VAULT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'cash_refund_credited' => ['Mecarvi Cash Refund Credited', '{{amount}} was refunded to your Mecarvi Cash', 'A refund was added to your Mecarvi Cash.', self::VAULT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'cash_reversed' => ['Mecarvi Cash Transaction Reversed', 'A Mecarvi Cash transaction was reversed', 'A Mecarvi Cash transaction was reversed.', self::VAULT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'cash_adjusted' => ['Mecarvi Cash Balance Adjustment', 'Your Mecarvi Cash balance was adjusted', 'Your Mecarvi Cash balance was adjusted.', self::VAULT_LINES, 'View Mecarvi Vault', 'vault_url'],
                ],
                'Store Credit' => [
                    'store_credit_issued' => ['Store Credit Issued', 'You received {{amount}} store credit', 'Store credit was added to your Vault.', [...self::CREDIT_LINES, 'expiry_date'], 'View Mecarvi Vault', 'vault_url'],
                    'store_credit_redeemed' => ['Store Credit Redeemed', 'You used {{amount}} store credit', 'You paid with store credit.', self::CREDIT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'store_credit_refund_credited' => ['Store Credit Refund Credited', '{{amount}} was refunded to your store credit', 'A refund was added to your store credit.', self::CREDIT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'store_credit_reversed' => ['Store Credit Transaction Reversed', 'A store credit transaction was reversed', 'A store credit transaction was reversed.', self::CREDIT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'store_credit_adjusted' => ['Store Credit Balance Adjustment', 'Your store credit balance was adjusted', 'Your store credit balance was adjusted.', self::CREDIT_LINES, 'View Mecarvi Vault', 'vault_url'],
                    'store_credit_expired' => ['Store Credit Expired', '{{amount}} of your store credit expired', 'Part of your store credit has expired.', [...self::CREDIT_LINES, 'expiry_date'], 'View Mecarvi Vault', 'vault_url'],
                    'store_credit_expiring' => ['Store Credit Expire Reminder', '{{amount}} of your store credit expires on {{expiry_date}}', 'Some of your store credit expires soon. Use it before then.', ['amount', 'expiry_date', 'store_credit_balance'], 'Use Store Credit', 'vault_url'],
                ],
            ],

            'loyalty' => [
                'Loyalty Program' => [
                    'loyalty_account_disabled' => ['Loyalty Account Disabled', 'Your loyalty account is disabled', 'Your loyalty account was disabled. You cannot earn or use points for now.', ['points_balance', 'reason', 'date'], 'Contact Support', 'support_url'],
                    'loyalty_account_enabled' => ['Loyalty Account Re-enabled', 'Your loyalty account is active again', 'Your loyalty account is active again.', ['points_balance', 'date'], 'View Rewards', 'loyalty_url'],
                    'loyalty_points_earned' => ['Loyalty Points Earned', 'You earned {{points_earned}} points', 'You earned loyalty points.', ['points_earned', 'reward_reference', 'points_balance'], 'View Rewards', 'loyalty_url'],
                    'loyalty_point_redemption' => ['Loyalty Points Redeemed', 'You used {{points_redeemed}} points', 'You used loyalty points.', ['points_redeemed', 'reward_description', 'reward_reference', 'points_balance'], 'View Rewards', 'loyalty_url'],
                    'loyalty_points_reversed' => ['Loyalty Points Reversed', 'A points transaction was reversed', 'A loyalty points transaction was reversed.', ['points', 'reason', 'order_number', 'points_balance'], 'View Rewards', 'loyalty_url'],
                    'loyalty_points_adjusted' => ['Loyalty Points Adjustment', 'Your points balance was adjusted', 'Our team adjusted your loyalty points.', ['points_change', 'reason', 'points_balance'], 'View Rewards', 'loyalty_url'],
                    'loyalty_points_expiring' => ['Loyalty Points Expiration Reminder', '{{points_expiring}} of your points expire on {{expiry_date}}', 'Some of your loyalty points expire soon. Use them before then.', ['points_expiring', 'expiry_date', 'points_balance'], 'Use Points', 'loyalty_url'],
                    'loyalty_points_expired' => ['Loyalty Points Expired', '{{points_expired}} of your points expired', 'Some of your loyalty points have expired.', ['points_expired', 'points_balance'], 'View Rewards', 'loyalty_url'],
                    'loyalty_tier_upgraded' => ['Loyalty Tier Upgraded', 'You reached the {{tier_name}} tier', 'Congratulations! You moved up to a new loyalty tier.', ['previous_tier', 'tier_name', 'tier_benefits', 'points_balance'], 'View Benefits', 'loyalty_url'],
                    'loyalty_tier_downgraded' => ['Loyalty Tier Downgraded', 'Your loyalty tier is now {{tier_name}}', 'Your loyalty tier has changed.', ['previous_tier', 'tier_name', 'tier_benefits', 'points_balance'], 'View Benefits', 'loyalty_url'],
                    'loyalty_program_changes' => ['Loyalty Program Changes Notification', 'Changes to the loyalty program', 'We are changing our loyalty program. Please read the changes below.', ['changes', 'effective_date'], 'View Loyalty Program', 'loyalty_url'],
                ],
            ],

            'account' => [
                'Registration & Verification' => [
                    'account_registered' => ['Account Registration Confirmation', 'Welcome to {{site_name}}', 'Thank you for registering. Your account is ready.', ['customer_email', 'account_type'], 'Go to My Account', 'account_url'],
                    'account_email_otp' => ['Email Verification Code (OTP)', 'Your verification code', 'Use this code to verify your email address. Do not share it with anyone.', ['verification_code', 'expires_in'], null, null],
                    'account_phone_otp' => ['Phone Verification Code (OTP – SMS)', 'Phone verification code', '{{verification_code}} is your {{site_name}} verification code. It expires in {{expires_in}}. Do not share it with anyone.', [], null, null],
                ],
                'Account Status' => [
                    'account_closure_denied' => ['Account Closure Request Denied', 'Your request to close your account was denied', 'We could not close your account.', ['reason'], 'Contact Support', 'support_url'],
                    'account_closed' => ['Account Successfully Closed', 'Your account is closed', 'Your account was closed. We are sorry to see you go.', ['date'], null, null],
                    'account_banned' => ['Account Banned', 'Your account was banned', 'Your account was banned and can no longer be used.', ['reason', 'date'], 'Contact Support', 'support_url'],
                    'account_deactivated' => ['Account Temporarily Restricted / Deactivated', 'Your account is restricted', 'Your account was restricted and cannot be used for now.', ['reason', 'date'], 'Contact Support', 'support_url'],
                    'account_reactivated' => ['Account Reactivated / Reinstated', 'Your account is active again', 'Your account is active again. You can sign in as usual.', ['date'], 'Sign In', 'account_url'],
                ],
                'Account Information' => [
                    'account_email_updated' => ['Email Address Updated', 'Your email address was changed', 'The email address of your account was changed. If this was not you, contact us right away.', ['old_email', 'new_email', ...self::SECURITY_LINES], 'Review Account', 'account_url'],
                    'account_phone_updated' => ['Phone Number Updated', 'Your phone number was changed', 'The phone number of your account was changed. If this was not you, contact us right away.', ['new_phone', ...self::SECURITY_LINES], 'Review Account', 'account_url'],
                    'account_name_updated' => ['Customer Name Updated', 'The name on your account was changed', 'The name on your account was changed.', ['old_name', 'new_name', 'date'], 'Review Account', 'account_url'],
                    'account_business_name_updated' => ['Business Name Updated', 'Your business name was changed', 'The business name on your account was changed.', ['old_name', 'new_name', 'date'], 'Review Account', 'account_url'],
                    'account_contact_person_updated' => ['Business Contact Person Updated', 'The contact person of your business account was changed', 'The contact person of your business account was changed.', ['old_name', 'new_name', 'date'], 'Review Account', 'account_url'],
                    'account_dob_updated' => ['Date of Birth Updated', 'Your date of birth was changed', 'The date of birth on your account was changed. If this was not you, contact us right away.', ['date'], 'Review Account', 'account_url'],
                    'account_address_added' => ['Address Added', 'An address on your account was added', 'An address on your account was added.', ['address', 'date'], 'View Addresses', 'address_url'],
                    'account_address_updated' => ['Address Updated', 'An address on your account was updated', 'An address on your account was updated.', ['address', 'date'], 'View Addresses', 'address_url'],
                    'account_address_deleted' => ['Address Deleted', 'An address on your account was deleted', 'An address on your account was deleted.', ['address', 'date'], 'View Addresses', 'address_url'],
                ],
                'Password & Security' => [
                    'account_password_reset_requested' => ['Password Reset Requested', 'Reset your password', 'We received a request to reset your password. If this was not you, ignore this email and your password stays the same.', ['verification_code', 'expires_in', ...self::SECURITY_LINES], 'Reset Password', 'reset_url'],
                    'account_password_changed' => ['Password Successfully Changed / Reset', 'Your password was changed', 'The password of your account was changed. If this was not you, contact us right away.', self::SECURITY_LINES, 'Review Account', 'account_url'],
                    'account_email_change_requested' => ['Email Address Change Requested', 'A change of your email address was requested', 'Someone asked to change the email address of your account. If this was not you, contact us right away.', ['new_email', ...self::SECURITY_LINES], 'Review Account', 'account_url'],
                    'account_2fa_enabled' => ['Two-Factor Authentication Enabled', 'Two-factor authentication was enabled', 'Two-factor authentication was enabled on your account.', self::SECURITY_LINES, 'Review Account', 'account_url'],
                    'account_2fa_disabled' => ['Two-Factor Authentication Disabled', 'Two-factor authentication was disabled', 'Two-factor authentication was disabled on your account.', self::SECURITY_LINES, 'Review Account', 'account_url'],
                    'account_2fa_reset' => ['Two-Factor Authentication Reset', 'Two-factor authentication was reset', 'Two-factor authentication was reset on your account. If this was not you, contact us right away.', self::SECURITY_LINES, 'Review Account', 'account_url'],
                    'account_recovery_requested' => ['Account Recovery Requested', 'A request to recover your account', 'We received a request to recover your account. If this was not you, contact us right away.', self::SECURITY_LINES, 'Continue Recovery', 'recovery_url'],
                    'account_recovery_completed' => ['Account Recovery Successfully Completed', 'Your account was recovered', 'Your account was recovered and you can sign in again.', self::SECURITY_LINES, 'Sign In', 'account_url'],
                    'account_suspicious_activity' => ['Suspicious Account Activity Detected', 'Unusual activity on your account', 'We noticed unusual activity on your account. If this was not you, change your password right away.', ['activity', ...self::SECURITY_LINES], 'Secure My Account', 'account_url'],
                    'account_locked' => ['Account Temporarily Locked Due to Failed Login Attempts', 'Your account is locked for a short time', 'Your account was locked after too many failed sign-in attempts.', ['locked_until', ...self::SECURITY_LINES], 'Reset Password', 'forgot_password_url'],
                    'account_new_device' => ['New Device Sign-In Detected', 'New sign-in to your account', 'Your account was opened on a device we have not seen before. If this was not you, change your password right away.', self::SECURITY_LINES, 'Secure My Account', 'account_url'],
                ],
                'Payment Methods' => [
                    'account_payment_method_added' => ['Payment Method Added', 'A payment method was added', 'A payment method was added to your account. If this was not you, contact us right away.', ['payment_method', 'date'], 'View Payment Methods', 'payment_methods_url'],
                    'account_payment_method_updated' => ['Payment Method Updated', 'A payment method was updated', 'A payment method on your account was updated. If this was not you, contact us right away.', ['payment_method', 'date'], 'View Payment Methods', 'payment_methods_url'],
                    'account_payment_method_deleted' => ['Payment Method Deleted', 'A payment method was removed', 'A payment method was removed from your account. If this was not you, contact us right away.', ['payment_method', 'date'], 'View Payment Methods', 'payment_methods_url'],
                ],
            ],

            'product_reports' => [
                'Report Product' => [
                    'product_report_response' => ['New Response Received', 'New reply to your report {{report_number}}', "Our team replied to your product report:\n\n{{response}}", self::REPORT_LINES, 'View & Respond', 'report_url'],
                    'product_report_resolved' => ['Report Resolved', 'Your report {{report_number}} is resolved', 'Your product report was resolved. {{resolution}}', self::REPORT_LINES, 'View Report', 'report_url'],
                    'product_report_denied' => ['Report Denied', 'Your report {{report_number}} was denied', 'We reviewed your product report and could not approve it.', [...self::REPORT_LINES, 'reason'], 'View Report', 'report_url'],
                    'product_report_closed' => ['Report Closed', 'Your report {{report_number}} is closed', 'Your product report is now closed.', self::REPORT_LINES, 'View Report', 'report_url'],
                ],
            ],

            'product_questions' => [
                'Product Questions' => [
                    'customer_product_question' => ['New Response Received', 'New answer to your question about {{product_name}}', "Your question:\n{{question}}\n\nAnswer from {{responder_name}}:\n{{answer}}", ['product_name'], 'View Question', 'question_url'],
                ],
            ],

            'credit_memos' => [
                'Credit Memos' => [
                    'credit_memo_issued' => ['Credit Memo Issued', 'Credit memo {{document_number}} was issued', 'We issued a credit memo for you.', ['document_number', 'invoice_number', 'issue_date', 'amount', 'remaining_balance', 'reason'], 'View Credit Memo', 'document_url'],
                    'credit_memo_applied' => ['Credit Memo Applied', 'Credit memo {{document_number}} was applied', 'Your credit memo was applied.', ['document_number', 'invoice_number', 'applied_amount', 'remaining_balance', 'date'], 'View Credit Memo', 'document_url'],
                    'credit_memo_cancelled' => ['Credit Memo Cancelled / Voided', 'Credit memo {{document_number}} was cancelled', 'Your credit memo was cancelled and can no longer be used.', ['document_number', 'invoice_number', 'amount', 'reason', 'date'], 'View Credit Memo', 'document_url'],
                ],
            ],

            'estimates' => [
                'Estimates' => [
                    'estimate_issued' => ['Estimate Issued', 'Your estimate {{document_number}}', 'Your estimate is ready.', self::ESTIMATE_LINES, 'View Estimate', 'document_url'],
                    'estimate_revised' => ['Revised Estimate Issued', 'Your revised estimate {{document_number}}', 'We updated your estimate. This version replaces the earlier one.', self::ESTIMATE_LINES, 'View Revised Estimate', 'document_url'],
                    'estimate_expiring' => ['Estimate Expiration Reminder', 'Estimate {{document_number}} expires on {{expiry_date}}', 'Your estimate is still open. Let us know before it expires if you want to go ahead.', self::ESTIMATE_LINES, 'View Estimate', 'document_url'],
                    'estimate_expired' => ['Estimate Expired', 'Estimate {{document_number}} has expired', 'Your estimate has expired. Contact us if you would like a new one.', self::ESTIMATE_LINES, 'View Estimate', 'document_url'],
                    'estimate_cancelled' => ['Estimate Cancelled / Voided', 'Estimate {{document_number}} was cancelled', 'Your estimate was cancelled and is no longer valid.', [...self::ESTIMATE_LINES, 'reason'], 'View Estimate', 'document_url'],
                ],
            ],

            'invoices' => [
                'Invoices' => [
                    'invoice_issued' => ['Invoice Issued', 'Your invoice {{document_number}}', 'Your invoice is ready.', self::INVOICE_LINES, 'View Invoice', 'document_url'],
                    'invoice_revised' => ['Revised Invoice Issued', 'Your revised invoice {{document_number}}', 'We updated your invoice. This version replaces the earlier one.', self::INVOICE_LINES, 'View Revised Invoice', 'document_url'],
                    'invoice_due_reminder' => ['Payment Due Reminder', 'Invoice {{document_number}} is due on {{due_date}}', 'Your invoice is due soon.', self::INVOICE_LINES, 'View Invoice', 'document_url'],
                    'invoice_overdue' => ['Payment Overdue', 'Invoice {{document_number}} is overdue', 'We have not received the payment for your invoice yet. Please pay it as soon as you can.', self::INVOICE_LINES, 'View Invoice', 'document_url'],
                    'invoice_payment_received' => ['Payment Received', 'We received your payment for invoice {{document_number}}', 'Thank you. We received your payment.', ['document_number', 'payment_amount', 'payment_date', 'amount', 'outstanding_balance'], 'View Invoice', 'document_url'],
                    'invoice_payment_failed' => ['Payment Failed', 'The payment for invoice {{document_number}} failed', 'The payment for your invoice did not go through. Please try again or use another payment method.', self::INVOICE_LINES, 'View Invoice', 'document_url'],
                    'invoice_payment_reversed' => ['Payment Reversed', 'A payment for invoice {{document_number}} was reversed', 'A payment for your invoice was reversed.', ['document_number', 'payment_amount', 'reason', 'outstanding_balance', 'date'], 'View Invoice', 'document_url'],
                    'invoice_payment_partially_reversed' => ['Payment Partially Reversed', 'Part of a payment for invoice {{document_number}} was reversed', 'Part of a payment for your invoice was reversed.', ['document_number', 'payment_amount', 'reason', 'outstanding_balance', 'date'], 'View Invoice', 'document_url'],
                    'invoice_cancelled' => ['Invoice Cancelled / Voided', 'Invoice {{document_number}} was cancelled', 'Your invoice was cancelled. No payment is needed.', ['document_number', 'invoice_date', 'amount', 'reason'], 'View Invoice', 'document_url'],
                ],
            ],

            'contracts' => [
                'Contracts' => [
                    'contract_ready' => ['Contract Ready for Signature', 'Contract {{contract_number}} is ready to sign', 'Your contract is ready. Please read it and sign it.', self::CONTRACT_LINES, 'View Contract', 'document_url'],
                    'contract_reminder' => ['Contract Signature Reminder', 'Reminder: contract {{contract_number}} is waiting for your signature', 'We are still waiting for your signature on this contract.', self::CONTRACT_LINES, 'View Contract', 'document_url'],
                    'contract_revised' => ['Revised Contract Ready for Signature', 'Revised contract {{contract_number}} is ready to sign', 'We updated your contract. Please read the new version and sign it.', self::CONTRACT_LINES, 'View Revised Contract', 'document_url'],
                    'contract_signed' => ['Contract Signed / Fully Executed', 'Contract {{contract_number}} is signed', 'Everyone has signed the contract and it is now in effect. Keep this email for your records.', self::CONTRACT_LINES, 'View Signed Contract', 'document_url'],
                    'contract_modification_requested' => ['Contract Modification Requested', 'A change to contract {{contract_number}} was requested', 'A change to your contract was requested. {{changes}}', self::CONTRACT_LINES, 'View Contract', 'document_url'],
                    'contract_cancelled' => ['Contract Cancelled / Voided', 'Contract {{contract_number}} was cancelled', 'This contract was cancelled before it took effect.', [...self::CONTRACT_LINES, 'reason'], 'View Contract', 'document_url'],
                    'contract_expiring' => ['Contract Expiration Reminder', 'Contract {{contract_number}} ends on {{end_date}}', 'Your contract ends soon. Contact us if you would like to renew it.', self::CONTRACT_LINES, 'View Contract', 'document_url'],
                    'contract_expired' => ['Contract Expired', 'Contract {{contract_number}} has expired', 'Your contract has ended.', self::CONTRACT_LINES, 'View Contract', 'document_url'],
                    'contract_terminated' => ['Contract Terminated', 'Contract {{contract_number}} was terminated', 'This contract was ended before its end date.', [...self::CONTRACT_LINES, 'reason', 'date'], 'View Contract', 'document_url'],
                ],
            ],
        ];
    }

    private const VAULT_LINES = ['reference_number', 'amount', 'date', 'description', 'reason', 'mecarvi_cash_balance'];
    private const CREDIT_LINES = ['reference_number', 'amount', 'date', 'description', 'reason', 'store_credit_balance'];
    private const SECURITY_LINES = ['date', 'time', 'ip_address', 'device', 'browser'];
    private const REPORT_LINES = ['report_number', 'product_name', 'order_number', 'report_category'];
    private const ESTIMATE_LINES = ['document_number', 'issue_date', 'amount', 'expiry_date'];
    private const INVOICE_LINES = ['document_number', 'invoice_date', 'due_date', 'amount', 'outstanding_balance'];
    private const CONTRACT_LINES = ['contract_number', 'contract_name', 'signature_deadline', 'start_date', 'end_date'];
}
