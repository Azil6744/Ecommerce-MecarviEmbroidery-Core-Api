<?php

/*
 * The approved email designs: colours, starting texts and which look each block of the message has.
 * Drawn by App\Support\EmailDesigns; admins edit the texts in Admin > Email Notifications.
 */

$member = fn (string $page, string $pink, string $teal, array $band, array $right, string $cell, ?array $highlight, array $button, array $more = []) => $more + [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'band' => $band, 'right' => $right, 'cell' => $cell,
    'highlight' => $highlight, 'button' => $button[0], 'button2' => $button[1], 'inset' => 26, 'text' => 26,
];
// $panel: teal panels, $grey: grey panels
$look = fn (string $page, string $pink, string $teal, string $panel, string $grey, array $more = []) => $more + [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $panel, 'grey' => $grey, 'bold_hi' => true,
];
$soft = ['bold_hi' => false];
$rule = ['rule' => true];
$bold = ['bold_footer' => 'last']; // only the company name
$paper = $rule + ['bold_footer' => 'all'];

$where = "Device: {{device}}\nBrowser: {{browser}}\nIP address: {{ip_address}}";
$plan = 'Membership plan: {{membership_plan}}';
$id = 'Membership ID: {{membership_id}}';
$view = ['View membership', 'membership_url'];
$account = ['View account', 'account_url'];
$pdf = ['p', '[Download PDF]({{pdf_url}})'];
$notYou = ['p', 'If you didn’t make this change, contact support immediately.'];
$estimate = "Estimate no.: {{document_number}}\nAccount no.: {{account_number}}";
$estimateAbout = ['about', 'Estimate description: {{description}}'];
$estimateSummary = fn (array $colors) => [
    ['half', "Estimate summary\nSubtotal: {{subtotal}}\nDiscount: {{discount}}\nShipping: {{shipping}}\nOther charges: {{other_charges}}\nTax: {{tax}}", ['head' => 'teal', 'back' => $colors[0]]],
    ['half', "Payment terms\nPayment terms: {{payment_terms}}\nDeposit required: {{deposit_amount}}\nRemaining balance: {{remaining_after_deposit}}\nBalance due: {{balance_due}}", ['head' => 'pink', 'back' => $colors[1]]],
    ['inline', "Estimated turnaround: {{turnaround}}\nCustomer notes: {{customer_notes}}"],
];
$invoiceAbout = fn (string $back) => ['about', 'Invoice description: {{description}}', ['back' => $back]];
$invoiceDetails = fn (string $date, bool $terms = true) => ['half', "Invoice details\nInvoice no.: {{document_number}}\nAccount no.: {{account_number}}\n{$date}\n" . ($terms ? "Payment terms: {{payment_terms}}\n" : '') . 'Bill to: {{bill_to}}'];
$invoiceSummary = ['half', "Invoice summary\nSubtotal: {{subtotal}}\nDiscount: {{discount}}\nShipping: {{shipping}}\nOther charges: {{other_charges}}\nTax: {{tax}}\nInvoice total: {{invoice_total}}", ['right' => true, 'total' => 'plain', 'total_line' => true]];
$paymentSummary = fn (string $color, string $paid = 'Payments received') => ['half', "Payment summary\nInvoice total: {{invoice_total}}\n{$paid}: {{payments_received}}\nOutstanding balance: {{outstanding_balance}}", ['right' => true, 'total' => $color]];

$twoFactor = fn (string $art, string $page, string $pink, string $teal, string $panel, string $subject, string $heading, string $intro, string $state, string $text, string $date, string $note, string $button) => [
    'art' => $art, 'colors' => $look($page, $pink, $teal, $panel, 'eef0f4', $bold + $rule),
    'subject' => $subject, 'heading' => $heading, 'button' => [$button, 'account_url'], 'place' => 'right',
    'blocks' => [
        ['p', $intro],
        ['wave', "Account protection\n{$state}\n{$text}"],
        ['rows', "{$date}: {{date_time}}\n{$where}"],
        ['p', $note],
    ],
];
$paymentMethod = fn (string $art, array $colors, string $subject, string $heading, string $intro, array $blocks, string $date, string $note, string $check) => [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'check' => $check,
    'button' => ['Manage payment methods', 'payment_methods_url'], 'place' => 'right',
    'blocks' => [['p', $intro], ...$blocks, ['rows', "{$date}: {{date_time}}\n{$where}"], ['p', $note]],
];
$updated = fn (string $art, array $colors, string $subject, string $heading, string $intro, array $blocks, string $date = 'Updated on') => [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'button' => $account,
    'blocks' => [['p', $intro], ...$blocks, ['rows', "{$date}: {{date_time}}\n{$where}"], $notYou],
];

return [
    /* ---------------------------------------------------------------- memberships */

    'customer_membership_refund' => [
        'art' => 'refund', 'colors' => $member('e2e7f3', 'ea026e', '017578', ['e8046d', 'eb036d'], ['017479', 'ffffff'], 'e5e8ee', ['f6f8fc', '017578', 'border:1px solid #e5e8ee;'], ['f0047d', 'ea036c'], ['tall' => true, 'center' => true, 'divider' => 'ffffff']),
        'subject' => 'Your Mecarvi membership refund has been issued', 'heading' => 'Membership refund issued', 'button' => $view,
        'blocks' => [
            ['p', 'Your refund for the {{membership_plan}} membership has been issued to your original payment method.'],
            ['band', "{$plan}\nRefund amount: {{refund_amount}}"],
            ['rows', "{$id}\nRefund reference: {{refund_reference}}\nRefund date: {{refund_date}}\nRefund method: {{refund_method}}"],
            ['highlight', 'Refund status: Issued', ['keep' => true]],
            ['p', 'The time it takes to appear in your account depends on your payment provider.'],
        ],
    ],
    'customer_membership_expire' => [
        'art' => 'expire', 'colors' => $member('e3e8f4', 'ee0278', '017f7d', ['eb0376', 'ed0171'], ['017f7d', 'ffffff'], 'e6e9ef', ['f8fafb', '027f7e', 'border:1px solid #e6e9ef;'], ['f30384', 'f30384'], ['tall' => true]),
        'subject' => 'Your Mecarvi membership expires soon', 'heading' => 'Membership expiration reminder', 'button' => ['Renew membership', 'membership_url'],
        'blocks' => [
            ['p', 'Your {{membership_plan}} membership is scheduled to expire soon. Renew before the expiration date to continue enjoying your membership benefits without interruption.'],
            ['band', "{$plan}\nExpires on: {{expiry_date}}"],
            ['rows', "{$id}\nAuto-renewal: {{auto_renewal}}"],
            ['highlight', 'Time remaining: {{days_left}}'],
            ['p', 'Renew before your membership expires.'],
        ],
    ],
    'customer_membership_expired' => [
        'art' => 'expired', 'colors' => $member('e3e8f4', 'fb0292', '03a893', ['fe048f', 'ed016c'], ['d4fbf5', '000000'], 'e8ebf3', ['fadfed', 'c0004f'], ['ff0598', 'ee0171'], ['tall' => true]),
        'subject' => 'Your Mecarvi membership has expired', 'heading' => 'Membership expired', 'button' => ['Renew membership', 'membership_url'],
        'blocks' => [
            ['p', 'Your {{membership_plan}} membership has expired. Your membership benefits are no longer available, but you can renew your membership to restore access.'],
            ['band', "{$plan}\nExpired on: {{expiry_date}}"],
            ['rows', $id],
            ['highlight', 'Membership status: Expired', ['keep' => true]],
            ['p', 'Restore access to your membership benefits.'],
        ],
    ],
    'membership_plan_changes' => [
        'art' => 'plan_changes', 'colors' => $member('e4e9f5', 'fe0a8a', '03c8ae', ['fc0e8e', 'e7026a'], ['fc0e8e', 'ffffff'], 'eceff7', null, ['fc098d', 'ec0373'], ['tall' => true, 'grey' => 'e8ebf3']),
        'subject' => 'Important update to your Mecarvi membership plan', 'heading' => 'Membership plan changes', 'button' => ['Manage membership', 'membership_url'],
        'blocks' => [
            ['p', 'We’re updating the pricing of your {{membership_plan}} membership. The new rate will apply from your next renewal.'],
            ['swap', "Current monthly rate: {{old_price}}\nNew monthly rate: {{new_price}}"],
            ['rows', "{$plan}\n{$id}\nEffective date: {{effective_date}}\nBilling cycle: {{billing_cycle}}\nBenefits: {{benefits_change}}\nOther changes: {{changes}}"],
            ['p', 'You can manage your membership before the new rate takes effect.'],
        ],
    ],
    'customer_membership_payment_failed' => [
        'art' => 'payment_failed', 'colors' => $member('e6e8f5', 'ff0983', '04a993', ['fc0b83', 'e8016a'], ['def3f0', '000000'], 'edf0f8', ['fedcea', 'c0004f'], ['fe0d85', 'ee0271']),
        'subject' => 'Your Mecarvi membership renewal payment failed', 'heading' => 'Renewal payment failed', 'button' => ['Update payment method', 'payment_methods_url'],
        'blocks' => [
            ['p', 'We were unable to process the renewal payment for your {{membership_plan}} membership. Please review your payment method to avoid an interruption in your benefits.'],
            ['band', "{$plan}\nRenewal amount: {{renewal_amount}}"],
            ['rows', "{$id}\nRenewal date: {{renewal_date}}\nPayment method: {{payment_method}}\nPayment attempt: {{payment_attempt_date}}\nPayment failure reason: {{failure_reason}}"],
            ['highlight', 'Payment status: Failed', ['keep' => true]],
            ['p', 'Update your payment method to complete your renewal.'],
        ],
    ],
    'customer_membership_reactivated' => [
        'art' => 'reactivated', 'colors' => $member('e8ebf3', 'f9107a', '05a08d', ['fd117e', 'e6026c'], ['def3f2', '000000'], 'edf0f6', ['dcf6f2', '127165'], ['f30e79', 'e7046b']),
        'subject' => 'Your Mecarvi membership has been reactivated', 'heading' => 'Membership reactivated', 'button' => $view,
        'blocks' => [
            ['p', 'Your {{membership_plan}} membership has been successfully reactivated. You now have access to your membership benefits again.'],
            ['band', "{$plan}\nReactivated on: {{reactivated_date}}"],
            ['rows', "{$id}\nPrevious status: {{previous_status}}"],
            ['highlight', 'Membership status: Active', ['keep' => true]],
            ['p', 'Explore your restored membership benefits.'],
        ],
    ],
    'customer_membership_upgraded' => [
        'art' => 'upgraded', 'colors' => $member('e9ecf4', 'fa0a70', '069d8c', ['f70a6c', 'f20867'], ['f70a6c', 'ffffff'], 'eff1f5', ['e2f9f7', '0b9d8d'], ['fc177c', 'f6046d'], ['grey' => 'eaecef']),
        'subject' => 'Your Mecarvi membership has been upgraded', 'heading' => 'Membership upgraded', 'button' => $view,
        'blocks' => [
            ['p', 'Your membership has been successfully upgraded. Welcome to {{new_plan}} — your new benefits are now available.'],
            ['swap', "Previous plan: {{previous_plan}}\nNew plan: {{new_plan}}"],
            ['rows', "{$id}\nEffective date: {{effective_date}}\nBilling cycle: {{billing_cycle}}\nNext renewal: {{next_billing_date}}\nPayment method: {{payment_method}}"],
            ['strip', "Upgrade amount paid: {{amount_paid}}\nNew monthly renewal: {{renewal_amount}}"],
            ['p', 'Your upgraded benefits are ready to use.'],
        ],
    ],
    'customer_membership_cancelled' => [
        'art' => 'cancelled', 'colors' => $member('e9ecf4', 'f51077', '069d8d', ['fd167b', 'ea076c'], ['e2f4f3', '000000'], 'eff1f5', ['e1f3f2', '15897a'], ['fe157b', 'f20e71']),
        'subject' => 'Your Mecarvi membership cancellation', 'heading' => 'Membership cancelled', 'button' => $view,
        'blocks' => [
            ['p', 'Your {{membership_plan}} membership cancellation has been confirmed. Your benefits remain available until the end of your current billing period.'],
            ['band', "{$plan}\nAccess ends: {{access_end_date}}"],
            ['rows', "{$id}\nCancelled on: {{cancelled_date}}\nCancellation type: {{cancellation_type}}\nCancellation reason: {{reason}}\nRefund amount: {{refund_amount}}"],
            ['highlight', 'Auto-renewal: Disabled', ['keep' => true]],
            ['p', 'Your membership will not renew automatically.'],
        ],
    ],
    'customer_membership_suspended' => [
        'art' => 'suspended', 'colors' => $member('e8ebf3', 'f61379', '06998b', ['fe167e', 'e8046a'], ['dff4f2', '000000'], 'f2f3f7', ['fde5f2', 'c0145f'], ['f11274', 'e50668']),
        'subject' => 'Your Mecarvi membership has been suspended', 'heading' => 'Membership suspended', 'button' => $view,
        'blocks' => [
            ['p', 'Your {{membership_plan}} membership has been temporarily suspended. Your membership benefits will be unavailable until the suspension is lifted.'],
            ['band', "{$plan}\nSuspended on: {{suspended_date}}"],
            ['rows', "{$id}\nSuspension reason: {{reason}}"],
            ['highlight', 'Membership status: Suspended', ['keep' => true]],
            ['p', 'Contact support for assistance with restoring your membership.'],
        ],
    ],
    'customer_membership_downgraded' => [
        'art' => 'downgraded', 'colors' => $member('e8ebf3', 'fa0772', '06a18f', ['fd0d75', 'fa0870'], ['fd0d75', 'ffffff'], 'eef0f6', ['e1faf8', '0b9685'], ['fc187d', 'f6046f'], ['grey' => 'eae9f0']),
        'subject' => 'Your Mecarvi membership has been downgraded', 'heading' => 'Membership downgraded', 'button' => $view,
        'blocks' => [
            ['p', 'Your membership has been successfully changed from {{previous_plan}} to {{new_plan}}. Your new plan is now active.'],
            ['swap', "Previous plan: {{previous_plan}}\nNew plan: {{new_plan}}"],
            ['rows', "{$id}\nEffective date: {{effective_date}}\nBilling cycle: {{billing_cycle}}\nNext renewal: {{next_billing_date}}\nPayment method: {{payment_method}}"],
            ['strip', "Amount charged today: {{amount_paid}}\nNew monthly renewal: {{renewal_amount}}"],
            ['p', 'View your updated membership benefits.'],
        ],
    ],
    'customer_membership_subscription' => [
        'art' => 'subscription', 'colors' => $member('e9edf2', 'f91375', '079080', ['fb1577', 'ea0a6c'], ['e3f6f4', '000000'], 'f1f2f6', ['e0f5f5', '15806f'], ['f81176', 'ec0869']),
        'subject' => 'Your Mecarvi membership is active', 'heading' => 'Membership activated', 'button' => $view,
        'blocks' => [
            ['p', 'Welcome to {{membership_plan}}! Your membership is now active, and you can start enjoying your benefits.'],
            ['band', "{$plan}\nActivated on: {{activated_date}}"],
            ['rows', "{$id}\nBilling cycle: {{billing_cycle}}\nNext renewal: {{next_billing_date}}\nPayment method: {{payment_method}}"],
            ['highlight', 'Amount paid: {{amount_paid}}'],
            ['p', 'Explore your membership benefits.'],
        ],
    ],
    'customer_membership_renewal_reminder' => [
        'art' => 'renewal_reminder', 'colors' => $member('edeff3', 'ef1676', '07907d', ['f41673', 'e30967'], ['e2f6f6', '000000'], 'f1f2f6', ['e2f4f3', '157a68'], ['f51473', 'e90b63']),
        'subject' => 'Your Mecarvi membership renews soon', 'heading' => 'Your membership renews soon', 'button' => ['Manage membership', 'membership_url'],
        'blocks' => [
            ['p', 'Your {{membership_plan}} membership is scheduled to renew automatically. Here are your upcoming renewal details.'],
            ['band', "{$plan}\nRenewal date: {{renewal_date}}"],
            ['rows', "Billing cycle: {{billing_cycle}}\nPayment method: {{payment_method}}"],
            ['highlight', 'Renewal amount: {{renewal_amount}}'],
            ['p', 'Review your membership and payment details before your renewal date.'],
        ],
    ],

    /* ---------------------------------------------------------------- account security */

    'account_2fa_reset' => $twoFactor('tfa_reset', 'c5e0fd', 'fd0384', '036f71', '045d66', 'Your Mecarvi two-factor authentication has been reset', 'Two-factor authentication reset', 'Two-factor authentication has been reset on your Mecarvi account.', '2FA reset complete', 'Review your verification settings and set up your preferred authentication method.', 'Reset on', 'If you didn’t authorize this reset, secure your account immediately and contact support.', 'Manage security'),
    'account_2fa_disabled' => $twoFactor('tfa_disabled', 'c6e1fc', 'fd0282', '017071', '025f64', 'Two-factor authentication is disabled on your Mecarvi account', 'Two-factor authentication disabled', 'Two-factor authentication has been disabled on your Mecarvi account.', '2FA is disabled', 'Your account no longer requires a second verification step when signing in.', 'Disabled on', 'If you didn’t make this change, secure your account immediately.', 'Secure my account'),
    'account_2fa_enabled' => $twoFactor('tfa_enabled', 'cae3ff', 'fd037f', '027375', '025e66', 'Two-factor authentication is enabled on your Mecarvi account', 'Two-factor authentication enabled', 'Two-factor authentication has been successfully enabled on your Mecarvi account.', '2FA is enabled', 'An additional verification step is now required when you sign in.', 'Enabled on', 'If you didn’t make this change, contact support immediately.', 'Manage security'),
    'account_recovery_completed' => [
        'art' => 'recovery_completed', 'colors' => $look('cbe2fd', 'fd047c', '036c6d', '036c6d', 'e1e9f2', $bold + $rule), 'check' => 'recovery_completed-check',
        'subject' => 'Your Mecarvi account access has been restored', 'heading' => 'Account recovery completed', 'button' => ['Sign in', 'account_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'Your account recovery has been successfully completed. You can now access your Mecarvi account again.'],
            ['tile', "Account email: {{customer_email}}\n✓ Access restored", ['picture' => 'recovery_completed-shield']],
            ['rows', "Recovered on: {{date_time}}\n{$where}"],
            ['p', 'If you didn’t request or complete this recovery, contact support immediately.'],
        ],
    ],
    'account_recovery_requested' => [
        'art' => 'recovery_requested', 'colors' => $look('cee5fd', 'fe027b', '016b67', '016c68', 'e6ecf3', $bold + $rule),
        'subject' => 'Your Mecarvi account recovery request', 'heading' => 'Account recovery requested', 'button' => ['Continue recovery', 'recovery_url'], 'place' => 'before_last',
        'blocks' => [
            ['p', 'We’ve received a request to recover access to your Mecarvi account.'],
            ['request', "Account email: {{customer_email}}\nRequested on: {{date_time}}\nRecovery request received", ['picture' => 'recovery_requested-clock']],
            ['p', 'Follow the account recovery instructions to verify your identity and regain access.'],
            ['p', 'If you didn’t request account recovery, contact support immediately.'],
        ],
    ],
    'account_suspicious_activity' => [
        'art' => 'suspicious', 'colors' => $look('d0e5fe', 'fd047a', '026d6b', '026b6a', 'e9ecf6', $bold + $rule),
        'subject' => 'Security alert: unusual activity on your Mecarvi account', 'heading' => 'Suspicious account activity detected', 'button' => ['Secure my account', 'account_url'], 'place' => 'before_last',
        'blocks' => [
            ['p', 'We detected unusual activity on your Mecarvi account. Please review the activity below to help keep your account secure.'],
            ['alert', "Detected activity\n{{activity}}\nDetected on: {{date_time}}\n{$where}", ['picture' => 'suspicious-shield']],
            ['p', 'If you don’t recognize this activity, change your password and review your account immediately.'],
            ['p', 'If you recognize this activity, no further action is required.'],
        ],
    ],
    'account_locked' => [
        'art' => 'locked', 'colors' => $look('d5e5fd', 'fa0175', '016c6c', '016a6b', 'e5eaf6', $rule),
        'subject' => 'Your Mecarvi account is temporarily locked', 'heading' => 'Account temporarily locked', 'button' => ['Reset password', 'forgot_password_url'], 'place' => 'before_last', 'align' => 'left',
        'blocks' => [
            ['p', 'For your protection, we’ve temporarily locked your account after multiple unsuccessful sign-in attempts.'],
            ['lock', "Failed sign-in attempts: {{failed_attempts}} unsuccessful attempts\nTry again in: {{locked_for}}", ['picture' => 'locked-clock']],
            ['rows', "Locked on: {{date_time}}\n{$where}"],
            ['p', "If this was you, wait until the lock expires before trying again.\nIf you forgot your password, you can request a reset."],
            ['p', 'If you don’t recognize these attempts, contact support immediately.'],
        ],
    ],
    'account_email_change_requested' => [
        'art' => 'email_change', 'colors' => $look('dae9fd', 'fe0277', '016f6a', '026868', 'e1e5f1', $rule),
        'subject' => 'A change to your Mecarvi email address was requested', 'heading' => 'Email address change requested', 'button' => ['Secure my account', 'account_url'],
        'blocks' => [
            ['p', 'We received a request to change the email address associated with your Mecarvi account.'],
            ['change', "Current email address: {{old_email}}\nRequested new email address: {{new_email}}", ['picture' => 'email_change-arrow']],
            ['p', 'Your current email address will remain active until the change is verified.'],
            ['rows', "Requested on: {{date_time}}\n{$where}"],
            ['p', 'If you didn’t request this change, secure your account and contact support immediately.'],
        ],
    ],
    'account_password_changed' => [
        'art' => 'password_changed', 'colors' => $look('dfeafd', 'fb016f', '03706f', '006968', 'e1e9f2', $rule),
        'subject' => 'Your Mecarvi password has been reset', 'heading' => 'Password successfully reset', 'button' => ['Sign in', 'account_url'],
        'blocks' => [
            ['p', 'Your Mecarvi account password has been successfully reset.'],
            ['password', "Password updated\nYour new password is ready to use."],
            ['rows', "Account email: {{customer_email}}\nReset on: {{date_time}}\n{$where}"],
            ['p', 'If you didn’t reset your password, contact support immediately.'],
        ],
    ],
    'account_password_reset_requested' => [
        'art' => 'password_reset', 'colors' => $look('e3ecfd', 'ff027e', '047075', '026a70', 'e9ecf6', ['no_line' => true] + $rule),
        'subject' => 'Reset your Mecarvi password', 'heading' => 'Reset your password', 'button' => ['Reset password', 'reset_url'], 'place' => 'panel',
        'blocks' => [
            ['p', 'We received a request to reset the password for your Mecarvi account.'],
            ['reset', 'Account email: {{customer_email}}'],
            ['clock', 'Reset link expires in **{{expires_in}}.**', ['picture' => 'password_reset-clock']],
            ['p', "If you didn’t request a password reset, you can ignore this email.\nYour password will remain unchanged."],
        ],
    ],
    'account_new_device' => [
        'art' => 'new_device', 'colors' => $look('d7e8fe', 'fd047a', '036c6d', '016b6e', 'e2e7f3', $rule),
        'subject' => 'New sign-in to your Mecarvi account', 'heading' => 'New device sign-in detected', 'button' => ['Secure my account', 'account_url'],
        'blocks' => [
            ['p', 'A sign-in to your Mecarvi account was detected from a new device.'],
            ['device', "{{device}}\nBrowser: {{browser}}\nIP address: {{ip_address}}\nSigned in: {{date_time}}", ['picture' => 'new_device-phone']],
            ['p', 'If this was you, no action is required.'],
            ['p', 'If you don’t recognize this sign-in, secure your account immediately.'],
        ],
    ],

    /* ---------------------------------------------------------------- payment methods */

    'account_payment_method_added' => $paymentMethod('pm_added', $look('c1defb', 'fd037e', '03666a', '02676c', 'eceef0', $bold + $rule), 'A payment method was added to your Mecarvi account', 'Payment method added', 'A new payment method has been successfully added to your Mecarvi account.',
        [['card', "Payment method: {{payment_method}}\nExpiration: {{card_expiry}}\n✓ Successfully added"]], 'Added on', 'If you didn’t add this payment method, contact support immediately.', 'pm_added-check'),
    'account_payment_method_updated' => $paymentMethod('pm_updated', $look('b9dafc', 'fe027d', '026261', '025f62', 'eeedf0', $bold + $rule + ['box' => 'f3f5f7', 'old' => 'e5e8ee', 'new' => 'fefefe']), 'Your Mecarvi payment method has been updated', 'Payment method updated', 'Your saved payment method has been successfully updated.',
        [['card', "{{payment_method}}\n✓ Updated successfully"], ['fields', "Updated information | Previous | Updated\n{{updated_fields}}", ['boxed' => true]]], 'Updated on', 'If you didn’t update this payment method, contact support immediately.', 'pm_updated-check'),
    'account_payment_method_deleted' => $paymentMethod('pm_deleted', $look('b4d6ff', 'fe027b', '026261', '026161', 'ebedee', $bold + $rule), 'A payment method was removed from your Mecarvi account', 'Payment method deleted', 'A saved payment method has been removed from your Mecarvi account.',
        [['card', "Removed payment method: {{payment_method}}\n⊖ No longer saved", ['muted' => '4a4d55']], ['p', 'This payment method is no longer available for future purchases.']], 'Deleted on', 'If you didn’t remove this payment method, contact support immediately.', 'pm_added-check'),

    /* ---------------------------------------------------------------- account updates */

    'account_contact_person_updated' => $updated('contact_person', $look('e7eefc', 'ff027e', '017671', '007570', 'e2e5ed', $soft + $rule + ['body' => 'f5f7fb']), 'Your Mecarvi business contact person has been updated', 'Business contact person updated', 'The contact person on your Mecarvi business account has been successfully updated.',
        [['inline', 'Business: {{business_name}}'], ['boxes', "Previous contact person: {{old_name}}\nNew contact person: {{new_name}}", ['picture' => 'contact_person-arrow']]]),
    'account_business_name_updated' => $updated('business_name', $look('e9eefa', 'fe0683', '037b74', '017874', 'e5e8ee', $soft + $rule + ['body' => 'f6f8fa']), 'Your Mecarvi business name has been updated', 'Business name updated', 'The business name on your Mecarvi account has been successfully updated.',
        [['boxes', "Previous business name: {{old_name}}\nNew business name: {{new_name}}", ['picture' => 'business_name-arrow']]]),
    'account_name_updated' => $updated('customer_name', $look('e9f1fc', 'ff0489', '01827b', '02807c', 'eaebef', $soft + $rule + ['edge' => 'c6c9d6']), 'Your Mecarvi customer name has been updated', 'Customer name updated', 'Your customer account name has been successfully updated.',
        [['boxes', "Previous customer name: {{old_name}}\nNew customer name: {{new_name}}", ['picture' => 'customer_name-arrow', 'flat' => true]]]),
    'account_phone_updated' => $updated('phone_updated', $look('eaeffb', 'ff0280', '048280', '03807d', 'eaebef', $soft + $rule + ['edge' => 'cacbd4']), 'Your Mecarvi phone number has been updated', 'Phone number updated', 'Your account phone number has been successfully updated.',
        [['boxes', "Previous phone number: {{old_phone}}\nNew phone number: {{new_phone}}", ['picture' => 'phone_updated-arrow', 'flat' => true]]]),
    'account_address_updated' => $updated('address_updated', $look('eaeffb', 'fe0587', '03837e', '027e7b', 'edeff3', $soft + $rule + ['edge' => 'c9ccd2']), 'Your Mecarvi address has been updated', 'Address updated', 'Your saved delivery address has been successfully updated.',
        [['boxes', "Previous address: {{old_address}}\nNew address: {{address}}", ['picture' => 'address_updated-arrow', 'flat' => true]]]),
    'account_address_added' => $updated('address_added', $look('e8f0fb', 'fe048b', '058381', '03817d', 'eef0f4', $soft + $rule), 'A new address has been added to your Mecarvi account', 'Address added', 'A new address has been successfully added to your Mecarvi account.',
        [['boxes', '✓ New address: {{address}}']], 'Added on'),
    'account_address_deleted' => $updated('address_deleted', $look('e9eefa', 'fc0687', '03817d', '047c7b', 'eef0f4', $soft + $rule), 'An address has been deleted from your Mecarvi account', 'Address deleted', 'An address has been successfully removed from your Mecarvi account.',
        [['boxes', '⊖ Deleted address: {{address}}']], 'Deleted on'),
    'account_email_updated' => $updated('email_updated', $look('eaeef2', 'f1037a', '047173', '047173', 'f2f3f7', $soft + $rule), 'Your Mecarvi email address has been updated', 'Email address updated', 'Your account email address has been successfully updated. Please use your new email address when signing in.',
        [['emails', "Previous email address: {{old_email}}\nNew email address: {{new_email}}", ['picture' => 'email_updated-check']]]),
    'account_email_otp' => [
        'art' => 'email_otp', 'colors' => $look('edeff3', 'ed0177', '026b6a', '026b6a', 'f3f5f7', $soft + $rule + ['text' => 24]),
        'subject' => 'Your Mecarvi email verification code', 'heading' => 'Verify your email address', 'button' => null,
        'blocks' => [
            ['p', 'Use the verification code below to verify your email address and continue.'],
            ['code', "Verification code: {{verification_code}}\nExpires in **{{expires_in}}**", ['picture' => 'email_otp-clock']],
            ['p', 'Enter this code on the verification screen. Do not share this code with anyone.'],
            ['p', 'If you didn’t request this code, you can ignore this email.'],
        ],
    ],
    'account_dob_updated' => [
        'art' => 'dob', 'colors' => $look('b4d6fd', 'ff037c', '026465', '046566', 'eef0f2', $bold + $rule), 'check' => 'dob-check',
        'subject' => 'Your birthday has been added to your Mecarvi account', 'heading' => 'Date of birth added', 'button' => ['View my account', 'account_url'],
        'blocks' => [
            ['p', 'Your date of birth has been successfully added to your Mecarvi account.'],
            ['birthday', "Your birthday: {{birthday}}\n✓ Saved to your profile"],
            ['promo', "Your special day, made even better.\nYou may receive exclusive birthday offers and special rewards on your birthday.", ['keep' => true]],
            ['p', 'If you didn’t make this change, contact support.'],
        ],
    ],

    /* ---------------------------------------------------------------- credit memos */

    'credit_memo_issued' => [
        'art' => 'cm_issued', 'colors' => $look('dfecfc', 'fd037e', '036d66', '036d67', 'eaeef6', $paper + ['box' => 'e9edf2']),
        'subject' => 'Your Mecarvi credit memo has been issued', 'heading' => 'Credit memo issued', 'button' => ['View credit memo', 'document_url'],
        'blocks' => [
            ['p', 'A credit memo has been issued for your invoice. You can review the details below.'],
            ['amount', "Credit amount: {{amount}} {{currency}}\nCredit memo no.: {{document_number}}\nIssued on: {{issue_date}}\nRelated invoice: {{invoice_number}}\nAccount no.: {{account_number}}"],
            ['reason', "Reason: {{reason}}\nDescription: {{description}}"],
            ['p', 'Your available credit can be applied to an eligible invoice.'],
            $pdf,
        ],
    ],
    'credit_memo_applied' => [
        'art' => 'cm_applied', 'colors' => $look('dbeafe', 'fe027b', '04726b', '02736d', 'e9ecf4', $paper),
        'subject' => 'Your Mecarvi credit memo has been applied', 'heading' => 'Credit memo applied', 'button' => ['View credit memo', 'document_url'],
        'blocks' => [
            ['p', 'Your credit memo has been successfully applied to your invoice.'],
            ['amount', "Credit applied: {{applied_amount}} {{currency}}\nCredit memo no.: {{document_number}}\nApplied on: {{applied_date}}\nApplied to invoice: {{applied_invoice}}\nAccount no.: {{account_number}}"],
            ['sums', "Invoice balance after credit: {{invoice_balance}}\nRemaining credit memo balance: {{remaining_balance}}"],
            ['p', 'The credit has reduced the outstanding balance on your invoice.'],
            $pdf,
        ],
    ],
    'credit_memo_cancelled' => [
        'art' => 'cm_voided', 'colors' => $look('d7e8fe', 'fe017d', '04786e', '00776f', 'e7eaf4', $paper),
        'subject' => 'Your Mecarvi credit memo has been voided', 'heading' => 'Credit memo voided', 'button' => null,
        'blocks' => [
            ['p', 'Your credit memo has been voided and is no longer available to apply to an invoice.'],
            ['amount', "Voided credit: {{amount}} {{currency}}\nCredit memo no.: {{document_number}}\nVoided on: {{voided_date}}\nRelated invoice: {{invoice_number}}\nAccount no.: {{account_number}}"],
            ['reason', "Reason: {{void_reason}}\nDescription: {{void_description}}"],
        ],
    ],

    /* ---------------------------------------------------------------- estimates */

    'estimate_issued' => [
        'art' => 'est_issued', 'colors' => $look('cee3fe', 'fe0375', '026e6c', '036969', 'e9edf2', $paper),
        'subject' => 'Your Mecarvi estimate is ready', 'heading' => 'Estimate issued', 'button' => ['View estimate', 'document_url'],
        'blocks' => [
            ['p', 'Your estimate is ready. Review the details and let us know how you’d like to proceed.'],
            ['amount', "{$estimate}\nIssued on: {{issue_date}}\nEstimated total: {{amount}} {{currency}}", ['right' => true]],
            ['bar', 'Valid until: {{expiry_date}}', ['picture' => 'est_issued-calendar']],
            $estimateAbout, ...$estimateSummary(['f1f3f4', 'eff1f3']), $pdf,
        ],
    ],
    'estimate_revised' => [
        'art' => 'est_revised', 'colors' => $look('cee3fe', 'fd016b', '01706a', '03716b', 'edeff3', $paper + ['bar' => 'eaeef6', 'old' => 'edeff3', 'new' => 'f8f8f8']),
        'subject' => 'Your revised Mecarvi estimate is ready', 'heading' => 'Revised estimate issued', 'button' => ['View estimate', 'document_url'],
        'blocks' => [
            ['p', 'Your estimate has been updated. Review the changes and revised details below.'],
            ['amount', "{$estimate}\nRevised on: {{revised_date}}\nRevised total: {{amount}} {{currency}}", ['right' => true]],
            ['bar', 'Valid until: {{expiry_date}}', ['picture' => 'est_issued-calendar']],
            $estimateAbout,
            ['fields', "Updated information\nField | Previous | Updated\n{{updated_fields}}", ['align' => 'center', 'widths' => [158, 170]]],
            ...$estimateSummary(['f1f3f4', 'f6f6f6']), $pdf,
        ],
    ],
    'estimate_expiring' => [
        'art' => 'est_soon', 'colors' => $look('cde1ff', 'fe0371', '006e67', '006964', 'edeff3', $paper),
        'subject' => 'Your Mecarvi estimate expires soon', 'heading' => 'Your estimate expires soon', 'button' => ['View estimate', 'document_url'],
        'blocks' => [
            ['p', 'This is a friendly reminder that your estimate is approaching its expiration date. Review your estimate before it expires.'],
            ['remaining', "Time remaining: {{days_left}}\nExpires on: {{expiry_date}}"],
            ['amount', "{$estimate}\nIssued on: {{issue_date}}\nEstimated total: {{amount}} {{currency}}", ['right' => true]],
            $estimateAbout,
            ['p', 'If you need more time, contact us before the expiration date.'],
            $pdf,
        ],
    ],
    'estimate_expired' => [
        'art' => 'est_expired', 'colors' => $look('cee3fe', 'ff0572', '026c68', '016a67', 'edeff3', $paper + ['bar' => 'eef0f4']),
        'subject' => 'Your Mecarvi estimate has expired', 'heading' => 'Your estimate has expired', 'button' => ['View estimate', 'document_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'Your estimate has reached its expiration date and is no longer valid.'],
            ['bar', 'Expired on: {{expiry_date}}', ['picture' => 'est_expired-calendar', 'large' => true]],
            ['amount', "{$estimate}\nIssued on: {{issue_date}}\nOriginal estimate total: {{amount}} {{currency}}", ['right' => true]],
            $estimateAbout,
            ['p', 'If you’re still interested, contact us for an updated estimate.'],
        ],
    ],
    'estimate_cancelled' => [
        'art' => 'est_voided', 'colors' => $look('c9dffe', 'f8037b', '016c68', '026866', 'edeff3', $paper + ['box' => 'eaeef6']),
        'subject' => 'Your Mecarvi estimate has been voided', 'heading' => 'Estimate voided', 'button' => null,
        'blocks' => [
            ['p', 'Your estimate has been voided and is no longer valid.'],
            ['amount', "{$estimate}\nIssued on: {{issue_date}}\nVoided on: {{voided_date}}\nOriginal estimate total: {{amount}} {{currency}}", ['right' => true]],
            ['reason', "Reason: {{void_reason}}\nDescription: {{void_description}}"],
        ],
    ],

    /* ---------------------------------------------------------------- invoices */

    'invoice_issued' => [
        'art' => 'inv_issued', 'colors' => $look('c4dcfd', 'fe027b', '026d6c', '016362', 'e7e6e9', $paper + ['panels' => ['037f7c', '01605e']]),
        'subject' => 'Your Mecarvi invoice is ready', 'heading' => 'Invoice issued', 'button' => ['View invoice', 'document_url'],
        'blocks' => [
            ['p', 'Your invoice is ready. Review the details and submit payment by the due date.'],
            ['invoice', "Amount due: {{amount_due}} {{currency}}\nDue {{due_date}}\n[Pay invoice]({{pay_url}})", ['picture' => 'inv_issued-calendar']],
            $invoiceAbout('e7e6e9'), $invoiceDetails('Issued on: {{invoice_date}}'), $invoiceSummary, $pdf,
        ],
    ],
    'invoice_revised' => [
        'art' => 'inv_revised', 'colors' => $look('c1dbfe', 'fe0277', '026d6b', '006968', 'e7e9eb', $paper + ['panels' => ['037f7c', '01605e'], 'old' => '', 'new' => '']),
        'subject' => 'Your revised Mecarvi invoice is ready', 'heading' => 'Revised invoice issued', 'button' => ['View invoice', 'document_url'],
        'blocks' => [
            ['p', 'Your invoice has been updated. Review the changes and revised invoice below.'],
            ['invoice', "Amount due: {{amount_due}} {{currency}}\nDue {{due_date}}\n[Pay invoice]({{pay_url}})", ['picture' => 'inv_issued-calendar']],
            $invoiceAbout('e7e9eb'),
            ['fields', "Updated information\nField | Previous | Updated\n{{updated_fields}}", ['back' => 'ffffff', 'line' => true, 'widths' => [160, 140]]],
            $invoiceDetails('Revised on: {{revised_date}}'), $invoiceSummary, $pdf,
        ],
    ],
    'invoice_due_reminder' => [
        'art' => 'inv_reminder', 'colors' => $look('c0daff', 'fe0279', '026868', '045e62', 'e7e9ed', $paper + ['panels' => ['045e62', '035d5f']]),
        'subject' => 'Reminder: your Mecarvi invoice payment is due soon', 'heading' => 'Invoice payment due reminder', 'button' => ['View invoice', 'document_url'],
        'blocks' => [
            ['p', 'This is a friendly reminder that your invoice payment is due soon. Please submit payment by the due date.'],
            ['invoice', "Outstanding balance: {{outstanding_balance}} {{currency}}\nDue in {{days_left}}\n{{due_date}}\n[Pay invoice]({{pay_url}})", ['picture' => 'inv_issued-calendar']],
            $invoiceAbout('e7e9ed'), $invoiceDetails('Issued on: {{invoice_date}}'), $paymentSummary('026868'), $pdf,
        ],
    ],
    'invoice_overdue' => [
        'art' => 'inv_overdue', 'colors' => $look('bfd9fd', 'fe057d', '036c6b', '016364', 'e4e6e7', $paper + ['panels' => ['016364', '026163']]),
        'subject' => 'Your Mecarvi invoice payment is overdue', 'heading' => 'Invoice payment overdue', 'button' => ['View invoice', 'document_url'],
        'blocks' => [
            ['p', 'Your invoice payment is now overdue. Please settle the outstanding balance as soon as possible.'],
            ['invoice', "Outstanding balance: {{outstanding_balance}} {{currency}}\n{{days_overdue}} overdue\nDue {{due_date}}\n[Pay invoice]({{pay_url}})", ['picture' => 'inv_overdue-calendar', 'badge' => 'd43034']],
            $invoiceAbout('e4e6e7'), $invoiceDetails('Issued on: {{invoice_date}}'), $paymentSummary('cf2027'),
            ['warning', 'Late fees may apply to overdue balances in accordance with your invoice payment terms.', ['picture' => 'inv_overdue-warning', 'edge' => 'd12f2e', 'back' => 'eceef0', 'keep' => true]],
            ['p', 'If you have already submitted payment, please disregard this reminder.'],
            $pdf,
        ],
    ],
    'invoice_payment_received' => [
        'art' => 'inv_received', 'colors' => $look('bfd9fd', 'ff027e', '026866', '016362', 'e5e5e7', $paper + ['panels' => ['02605e', '025d5d']]),
        'subject' => 'We received your Mecarvi invoice payment', 'heading' => 'Invoice payment received', 'button' => ['View invoice', 'document_url'],
        'blocks' => [
            ['p', 'Thank you. Your payment has been successfully received and applied to your invoice.'],
            ['invoice', "Payment received: {{payment_amount}} {{currency}}\nPayment successful\n{{payment_status}}", ['picture' => 'inv_received-check', 'strong' => true]],
            $invoiceAbout('e5e5e7'), $invoiceDetails('Issued on: {{invoice_date}}', false), $paymentSummary('026866', 'Total payments received'),
            ['titled', "Payment details\nPayment method: {{payment_method}}\nPayment date: {{payment_date}}\nTransaction ID: {{transaction_id}}\nReceipt no.: {{receipt_number}}", ['back' => 'eaeced']],
            ['p', '[Download receipt PDF]({{pdf_url}})'],
        ],
    ],
    'invoice_payment_failed' => [
        'art' => 'inv_failed', 'colors' => $look('bdd9fd', 'fc027d', '047167', '006f65', 'e8e8e8', $paper + ['panels' => ['02605c', '035f5a']]),
        'subject' => 'Your Mecarvi invoice payment was unsuccessful', 'heading' => 'Invoice payment failed', 'button' => ['View invoice', 'document_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'We were unable to process your invoice payment. Please review the details and try again.'],
            ['invoice', "Attempted payment: {{payment_amount}} {{currency}}\nPayment failed\n[Retry payment]({{pay_url}})", ['badge' => 'e10015', 'badge_picture' => 'inv_failed-x']],
            $invoiceAbout('e8e8e8'), $invoiceDetails('Issued on: {{invoice_date}}', false), $paymentSummary('047167'),
            ['titled', "Payment details\nPayment method: {{payment_method}}\nAttempted on: {{payment_date}}\nTransaction ID: {{transaction_id}}\nFailure reason: {{failure_reason}}", ['back' => 'ebebeb', 'red' => 'failure_reason']],
            ['p', 'The unsuccessful payment has not been applied to your invoice. You may retry or use another payment method.'],
        ],
    ],
    'invoice_payment_reversed' => [
        'art' => 'inv_reversed', 'colors' => $look('b5d6fd', 'fe028a', '017068', '026c66', 'e4e4e4', $paper + ['panels' => ['045f5c', '035853']]),
        'subject' => 'Your Mecarvi invoice payment has been reversed', 'heading' => 'Invoice payment reversed', 'button' => ['View invoice', 'document_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'Your invoice payment has been reversed in full.'],
            ['invoice', "Payment reversed: {{payment_amount}} {{currency}}\nReversed\nFull payment reversed", ['badge' => 'f0040b', 'badge_picture' => 'inv_reversed-arrow']],
            $invoiceAbout('e4e4e4'),
            ['list', "Invoice details\nInvoice no.: {{document_number}}\nAccount no.: {{account_number}}\nIssued on: {{invoice_date}}\nBill to: {{bill_to}}\nPayment due: {{due_date}}"],
            ['titled', "Payment details\nPayment method: {{payment_method}}\nOriginal payment date: {{original_payment_date}}\nOriginal payment amount: {{original_payment_amount}}\nOriginal transaction ID: {{original_transaction_id}}\nReversed on: {{reversed_on}}\nReversal reference: {{reversal_reference}}", ['back' => 'e8e8e8', 'width' => 240]],
            ['reason', 'Reason for reversal: {{reason}}', ['edge' => 'f80002', 'back' => 'ebebeb', 'size' => 19]],
        ],
    ],
    'invoice_payment_partially_reversed' => [
        'art' => 'inv_partial', 'colors' => $look('b4d6fd', 'fe028a', '03716b', '036d69', 'e4e4e4', $paper + ['panels' => ['025550', '035049']]),
        'subject' => 'Part of your Mecarvi invoice payment has been reversed', 'heading' => 'Invoice payment partially reversed', 'button' => ['View invoice', 'document_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'A portion of your invoice payment has been reversed.'],
            ['invoice', "Payment reversed: {{payment_amount}} {{currency}}\nReversed\nPartial payment reversal", ['badge' => 'f80406', 'badge_picture' => 'inv_reversed-arrow']],
            $invoiceAbout('e4e4e4'),
            ['list', "Invoice details\nInvoice no.: {{document_number}}\nAccount no.: {{account_number}}\nIssued on: {{invoice_date}}\nBill to: {{bill_to}}\nPayment due: {{due_date}}"],
            ['titled', "Payment details\nPayment method: {{payment_method}}\nOriginal payment date: {{original_payment_date}}\nOriginal payment amount: {{original_payment_amount}}\nOriginal transaction ID: {{original_transaction_id}}\nReversed on: {{reversed_on}}\nReversal reference: {{reversal_reference}}", ['back' => 'e7e7e7', 'width' => 240]],
            ['reason', 'Reason for reversal: {{reason}}', ['edge' => 'f80002', 'back' => 'ebebeb', 'size' => 19]],
        ],
    ],
    'invoice_cancelled' => [
        'art' => 'inv_voided', 'colors' => $look('eaeffb', 'fe028a', '04857d', '03817d', 'eef0f4', $soft + $rule),
        'subject' => 'Your Mecarvi invoice has been voided', 'heading' => 'Invoice voided', 'button' => ['View invoice', 'document_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'Your invoice has been voided and is no longer payable.'],
            ['titled', "Invoice details\nInvoice number: {{document_number}}\nIssued on: {{invoice_date}}\nVoided on: {{voided_date}}\nInvoice amount: {{amount}} {{currency}}\nStatus: VOIDED", ['back' => 'ffffff', 'line' => true, 'stamp' => 'db0421', 'width' => 214]],
            ['reason', 'Reason for voiding: {{void_reason}}', ['edge' => 'e20515', 'back' => 'fee9ee', 'ink' => 'cc0f15', 'size' => 19]],
        ],
    ],

    /* ---------------------------------------------------------------- product questions */

    'customer_product_question' => [
        'art' => 'question', 'colors' => $look('e8effd', 'fd038a', '01827b', '038479', 'eef0f4', $soft + $rule),
        'subject' => 'New response to your Mecarvi product question', 'heading' => 'New responses to your question', 'button' => ['View question', 'question_url'], 'place' => 'right',
        'blocks' => [
            ['p', 'New responses have been posted to your product question.'],
            ['product', "{{product_name}}\n{{product_brand}}"],
            ['question', "Your question | {{question_date}}\n{{question}}"],
            ['answer', "{{responder_name}} | {{responder_role}} | {{answer_date}}\nResponse\n{{answer}}", ['each' => 'responses']],
        ],
    ],
];
