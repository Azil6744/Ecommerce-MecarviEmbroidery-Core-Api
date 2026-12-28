<?php

/* The approved designs of the affiliate and Mecarvi Vault (store credit) emails. See designs.php. */

/* ------------------------------------------------------------------ affiliates */
$look = fn (string $page, string $pink, string $teal, string $panel, array $more = []) => $more + [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $panel, 'deep' => $panel, 'grey' => 'eeeef0', 'bold_hi' => true, 'rule' => true, 'bold_link' => true, 'bold_footer' => 'last', 'full' => true,
];
$plain = ['bold_footer' => 'none'];
$mail = fn (string $art, array $colors, string $subject, string $heading, array $button, array $blocks, array $more = []) => $more + [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'button' => $button, 'place' => 'right', 'blocks' => $blocks, 'hero' => 'right',
];
$support = ['Contact support', 'support_url'];
$dashboard = ['View affiliate dashboard', 'affiliate_url'];
$details = ['View payout details', 'payout_url'];
$request = ['View payout request', 'payout_url'];
$red = 'c40206';

// The affiliate card
$member = fn (string $text, array $rows, array $pill, string $back, string $shine, string $stripe) => ['sheet', "MECARVI AFFILIATE\n{{account_status}}\nAffiliate ID: {{affiliate_id}}\n{$text}", [
    'back' => $back, 'ink' => 'ffffff', 'shine' => [$shine, $stripe], 'pad' => '15px 20px 14px 24px', 'pills' => ['account_status' => $pill],
    'rows' => [['line', 'text0', ['short' => 'fc0470', 'size' => 21, 'right' => 'account_status']], ...$rows],
]];
$white = ['ink' => 'ffffff', 'labels' => 'ffffff', 'line' => 'b9cfd2', 'pad' => '9px 0 1px', 'size' => 21];
$lined = ['hr', 'c5d6d8'];
$next = fn (string $text) => ['lines', $text];
$reason = fn (string $title, string $back, string $ink, string $edge, string $text = '{{reason}}') => ['note', "{$title}\n{$text}", ['back' => $back, 'ink' => $ink, 'edge' => $edge, 'edge_width' => 7]];
$inner = fn (string $title, string $back, string $ink, string $bar, string $text) => ['note', "{$title}\n{$text}", ['back' => $back, 'ink' => $ink, 'bar' => $bar, 'pad' => '8px 14px 9px 9px']];
$link = fn (string $title, array $o) => ['referral', "{$title}\n[{{referral_text}}]({{referral_link}})", $o + ['border' => '4f9298']];

// Commissions
$commission = fn (string $label, array $pill, string $slash) => ['commission', "{$label}: {{commission_total}} {{currency}}\n{{commission_status}}\nOrder commission rate: {{commission_rate}}\nSign-up reward: {{signup_reward}} {{currency}}", ['pill' => $pill, 'slash' => $slash]];
$activities = fn (string $title, string $back, string $bar, string $ink, string $more = '') => ['activities', "{$title}\n{{activity}}\nSign-up date: {{signup_date}}\nOrder number: {{order_number}}\nOrder date: {{order_date}}\nPurchase date: {{purchase_date}}\nCommission ID: {{commission_id}}{$more}\n{{activity_amount}} {{currency}}\n{{activity_basis}}", ['rows' => 'activities', 'back' => $back, 'bar' => $bar, 'ink' => $ink]];
$why = "{{reason}}\nSign-up: {{signup_reason}}\nOrder: {{order_reason}}";
$dispute = 'If you disagree with this decision, you may submit a dispute through your affiliate dashboard.';

// Payouts
$ids = fn (string $last) => ['sheet', "Payout request ID: {{payout_id}}\nRequested on: {{requested_date}}\n{$last}", ['thin_top' => '5d9aa0', 'radius' => '0', 'pad' => '9px 4px 6px', 'rows' => [['cols', ['payout_id', 'requested_date', 'decided_date'], ['size' => 17, 'widths' => [36, 31, 33]]]]]];
$method = fn (string $title, string $back, string $more = '') => ['method', "{$title}\n{{payout_method}}\nBank: {{bank_name}}\nAccount ending in {{account_ending}}\nAccount: {{payout_account}}{$more}", ['back' => $back]];
$round = fn (string $ink, string $back, ?string $picture = null) => [$ink, $back, $ink, $picture, 24];
$released = 'Any funds reserved for this request will be released back to your available balance.';

/* ------------------------------------------------------------------ Mecarvi Vault */
$vault = fn (string $page, string $pink, string $teal) => [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $teal, 'grey' => 'e2e6ee', 'bold_hi' => true, 'rule' => true, 'bold_link' => true, 'bold_footer' => 'all', 'note_bold' => true, 'foot' => '8d9cc4',
];
$credit = fn (string $art, array $colors, string $subject, string $heading, array $blocks) => [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'button' => ['View Mecarvi Vault', 'vault_url'], 'place' => 'beside', 'blocks' => $blocks,
];
$facts = fn (string $text, array $right, string $back, string $title, array $more = []) => ['sheet', $text, $more + ['back' => $back, 'pad' => '10px 14px 12px 18px', 'rows' => [
    ['line', 'text0', ['bold' => true, 'size' => 19, 'ink' => $title]],
    ['lists', ['credit_id', 'transaction_id', 'adjustment_id', 'reversal_id', 'refund_type', 'issued_date', 'transaction_date', 'date', 'reversal_type', 'refund_reference', 'original_transaction_id', 'original_date', 'transaction_type', 'adjustment_type', 'status'], ['side' => $right, 'split' => $more['split_at'] ?? 53, 'line' => '8f9bb0', 'teal' => ['status' => $title]]],
]]];
$bought = fn (string $border, string $ink, string $back) => ['sheet', "Order details\nOrder number: {{order_number}}\nOrder date: {{order_date}}\nOrder total: {{order_total}} {{currency}}", ['border' => $border, 'pad' => '9px 10px 10px', 'need' => 'order_number', 'rows' => [
    ['line', 'text0', ['bold' => true, 'size' => 21, 'ink' => $ink, 'small' => 'vt-bag']], ['hr', $border], ['cols', ['order_number', 'order_date', 'order_total'], ['size' => [17, 17, 21], 'strong' => [false, false, true], 'widths' => [39, 28, 33], 'box' => $back, 'line' => '6f9ba4', 'unit' => $ink]],
]]];
$history = ['p', 'View your transaction history in Mecarvi Vault.'];

return [
    'affiliate_enrolled' => $mail('af_enrolled', $look('ececee', 'fe0474', '015a66', '013f48', $plain), 'Your Mecarvi affiliate account is active', 'Affiliate enrollment confirmed', $dashboard, [
        ['p', 'Welcome to the Mecarvi Affiliate Program. Your account is active and ready to earn commissions on qualifying referrals.'],
        $member("Order commission rate: {{commission_rate}}\nSign-up reward: {{signup_reward}} {{currency}}\nEnrolled on: {{enrolled_date}}\nMinimum payout: {{minimum_payout}} {{currency}}", [
            ['cols', ['affiliate_id', 'commission_rate', 'signup_reward'], ['label_bold' => false, 'widths' => [31, 38, 31]] + $white], $lined, ['lists', ['enrolled_date', 'minimum_payout'], ['side' => ['minimum_payout'], 'split' => 46, 'ink' => 'ffffff', 'line' => 'b9cfd2']],
        ], ['ffffff', '013640', 'ffffff', 'af-check-white'], '013640', '014a54', '0b626b'),
        $link('Your referral link', ['back' => 'def0f3', 'picture' => 'af-link-small']),
        ['lines', 'Share your link to earn commissions on qualifying sign-ups and purchases.'],
        ['trio', 'Referrals | Commissions | Payouts', ['pictures' => ['af-people', 'af-coins', 'af-wallet-small']]],
        ['p', '[View affiliate program terms]({{terms_url}})'],
    ], ['short' => 67, 'link_below' => true]),
    'affiliate_suspended' => $mail('af_suspended', $look('e9e8eb', 'fc027b', '026369', '023339', $plain), 'Your Mecarvi affiliate account has been suspended', 'Affiliate account suspended', $support, [
        ['p', 'Your affiliate account has been temporarily suspended. Your referral link and ability to earn new commissions are currently inactive.'],
        $member("Suspended on: {{suspended_date}}\nSuspended until: Further notice", [['cols', ['affiliate_id', 'suspended_date'], ['widths' => [42, 58]] + $white], $lined, ['line', 'text4', []]], ['c40206', 'fde5df', 'fde5df', 'af-pause'], '023339', '003c43', '01565e'),
        $reason('Reason for suspension', 'eceef2', $red, 'cd0003'),
        $next("**What happens next?**\nOutstanding commissions: Subject to eligibility review.\nPending payouts: Handled according to program terms.\nNew payout requests: Temporarily paused during review.\nAccount review: We’ll notify you once the review is complete."),
    ]),
    'affiliate_reactivated' => $mail('af_reactivated', $look('e7e9ed', 'ff037a', '055f65', '01373c'), 'Your Mecarvi affiliate account has been reactivated', 'Affiliate account reactivated', $dashboard, [
        ['p', 'Your affiliate account has been reactivated. You can now share your referral link and earn commissions on qualifying referrals again.'],
        $member("Reactivated on: {{reactivated_date}}\nOrder commission rate: {{commission_rate}}\nSign-up reward: {{signup_reward}} {{currency}}\nMinimum payout: {{minimum_payout}} {{currency}}", [
            ['cols', ['affiliate_id', 'reactivated_date'], ['widths' => [42, 58]] + $white], $lined, ['cols', ['commission_rate', 'signup_reward', 'minimum_payout'], ['colon' => true, 'label_bold' => false, 'size' => 19, 'widths' => [38, 30, 32], 'pad' => '2px 0'] + $white],
        ], ['055f65', 'e9f9f9', 'e9f9f9', 'af-check-teal'], '01373c', '03474d', '0b626b'),
        $link('Your referral link', ['back' => 'e3f7f7', 'picture' => 'af-link', 'inside' => true]),
        ['p', 'Referral tracking and commission earnings have been restored. You can also request payouts, subject to eligibility.'],
    ]),
    'affiliate_terminated' => $mail('af_terminated', $look('e9e8eb', 'fe0375', '025665', '013037'), 'Your Mecarvi affiliate account has been terminated', 'Affiliate account terminated', $support, [
        ['p', 'Your participation in the Mecarvi Affiliate Program has ended. Your referral link is no longer active, and you can no longer earn new commissions.'],
        $member('Terminated on: {{terminated_date}}', [['cols', ['affiliate_id', 'terminated_date'], ['widths' => [42, 58]] + $white]], ['c40206', 'fde5df', 'fde5df', 'af-x-red'], '013037', '01434f', '0b5a66'),
        $inner('Reason for termination', 'efefef', $red, 'd30b0d', '{{reason}}'),
        $next("**What happens next?**\nOutstanding commissions: Subject to final eligibility review.\nPending payouts: Processed according to program terms.\nNew payout requests: Disabled after termination."),
        ['p', 'To dispute this decision, contact support.'],
    ]),
    'affiliate_program_changes' => $mail('af_program', $look('ececee', 'fe046d', '02736d', '015d5b'), 'Important changes to your Mecarvi Affiliate Program', 'Affiliate program changes', ['View updated program terms', 'terms_url'], [
        ['p', 'We’re updating the Mecarvi Affiliate Program. Please review the changes below before they take effect.'],
        ['total', 'Effective date: {{effective_date}}', ['back' => '015d5b', 'label' => 'ffffff', 'ink' => 'ffffff', 'picture' => 'af-cal-white', 'line' => 'b5d3d1', 'radius' => '8px']],
        ['grid', "What’s changing\nProgram terms | Previous | New\n{{changes_table}}", ['back' => 'ffffff', 'title' => '015d5b', 'size' => 21, 'rule' => 'b9bdc3', 'widths' => [42, 26, 32], 'head_inks' => ['000000', '55585f'], 'column' => [2, '025b58', 'd1f2ee'], 'styles' => [['000000', true], ['55585f', false], ['025b58', true]]]],
        ['note', "How this affects you\nThe updated terms apply from the effective date. Eligible activity before that date remains subject to the previous terms. Previously earned commissions are unaffected. Pending payout requests follow the terms in place when submitted.", ['back' => 'ececee', 'ink' => '015d5b', 'picture' => 'af-info', 'line' => '6d9b9a']],
    ]),
    'affiliate_commission_approved' => $mail('af_approved', $look('edeff3', 'fe056b', '015d5c', '01575a'), 'Your Mecarvi affiliate commission has been approved', 'Affiliate commission approved', $dashboard, [
        ['p', 'Your commissions for the following qualifying referral activities have been approved.'],
        $commission('Total approved commission', ['01575a', 'ffffff', '01575a', 'af-okc-teal', 9], 'af-slash-mint'),
        ['facts', "Approved on: {{decided_date}}\nActivities: {{activities_count}}", ['untitled' => true, 'right' => ['activities_count']]],
        $activities('Approved referral activities', 'ebecf0', '075556', '01575a'),
        ['note', "**Payout eligibility: Subject to minimum payout**\nApproved commissions count toward your available earnings.", ['back' => 'cdf5ec', 'ink' => '01575a', 'picture' => 'af-wallet', 'line' => '4f908d', 'title_size' => 17]],
    ], ['short' => 62]),
    'affiliate_commission_denied' => $mail('af_denied', $look('e7e9ed', 'fe046f', '035a64', '025461'), 'Your Mecarvi affiliate commission has been denied', 'Affiliate commission denied', $dashboard, [
        ['p', 'Your commissions for the following referral activities have been denied.'],
        $commission('Total denied commission', ['d6080d', 'ffffff', 'd6080d', 'af-xc-red', 9], 'af-slash-grey'),
        ['facts', "Denied on: {{decided_date}}\nActivities: {{activities_count}}", ['untitled' => true, 'right' => ['activities_count']]],
        $activities('Denied referral activities', 'e6e9f1', 'd8060a', 'd6080d'),
        $inner('Reason for denial', 'fde3e5', $red, 'd40303', $why),
        ['p', "**Denied commissions are not eligible for payout.**\n{$dispute}"],
    ]),
    'affiliate_commission_reversed' => $mail('af_reversed', $look('e6e8ea', 'fe0279', '025164', '025164'), 'Your Mecarvi affiliate commission has been reversed', 'Affiliate commission reversed', $dashboard, [
        ['p', 'Previously approved commissions for the following referral activities have been reversed.'],
        $commission('Total commission reversed', ['d6080d', 'ffffff', 'd6080d', 'af-back-red', 9], 'af-slash-blue'),
        ['sheet', "Originally approved on: {{approved_date}}\nReversed on: {{decided_date}}\nActivities: {{activities_count}}", ['rows' => [['cols', ['approved_date', 'decided_date', 'activities_count'], ['size' => 17, 'strong' => false, 'colon' => true, 'widths' => [45, 33, 22], 'line' => '5f6670']]]]],
        $activities('Reversed referral activities', 'e0e9f8', 'd8060a', 'd6080d', "\nReversal ID: {{reversal_id}}\nReversal type: {{reversal_type}}"),
        $inner('Reason for reversal', 'fddadf', $red, 'd40303', $why),
        ['sheet', 'Updated available balance: {{available_balance}} {{currency}}', ['back' => 'd0e9ea', 'pad' => '8px 14px 9px 16px', 'rows' => [['line', 'available_balance', ['bold' => true, 'size' => 19, 'ink' => '025164']]]]],
        ['p', "Reversed commissions have been deducted from your affiliate earnings.\n{$dispute}"],
    ]),
    'affiliate_payout_requested' => $mail('af_requested', $look('eceef2', 'fe046f', '02656c', '02656c'), 'Your Mecarvi affiliate payout request has been received', 'Payout request received', $request, [
        ['p', 'Your affiliate payout request has been successfully submitted and is awaiting review.'],
        ['sheet', "REQUEST RECEIPT\n{{payout_status}}\nRequested amount: {{amount}} {{currency}}\nPayout request ID: {{payout_id}}\nRequested on: {{requested_date}}\nRequested payout method\n{{payout_method}}\n{{bank_name}} • Account ending in {{account_ending}}\nAccount: {{payout_account}}", ['border' => 'cfd6da', 'edge' => 'aed6db', 'edge_width' => 19, 'pad' => '10px 14px 13px 20px', 'pills' => ['payout_status' => $round('c4600a', 'ffffff')], 'rows' => [
            ['line', 'text0', ['spaced' => true, 'ink' => '6d7178', 'right' => 'payout_status']], ['line', 'amount', ['money' => 40, 'ink' => '02656c']], ['hr', 'c5cad0'], ['lists', ['payout_id', 'requested_date'], ['side' => ['requested_date'], 'split' => 54]], ['hr', 'c5cad0'],
            ['line', 'text5', ['bold' => true]], ['picture', ['payout_method', 'bank_name', 'account_ending', 'payout_account'], ['picture' => 'af-bank', 'styles' => [['bold' => true]], 'pad' => '5px 0 0']],
        ]]],
        ['steps', "Submitted\nReview pending\nRequest decision", ['states' => ['ok', 'wait', 'next']]],
        ['p', 'We’ll email you once your request has been reviewed and a decision has been made.'],
        ['note', 'Estimated review time: 3–5 business days.', ['italic' => true, 'keep_labels' => true, 'quiet' => '6d7178', 'pad' => '0 4px']],
    ], ['hero' => null, 'divider' => 'b9c0c9']),
    'affiliate_payout_approved' => $mail('af_payapproved', $look('efeef1', 'fe0471', '045d66', '045d66'), 'Your Mecarvi affiliate payout request has been approved', 'Affiliate payout request approved', $request, [
        ['p', 'Your payout request has been approved. Your payment will be processed to the payout method shown below.'],
        ['payout', "Approved amount: {{amount}} {{currency}}\nPayout status: Pending\n{{payout_status}}\nNet payout: {{net_amount}} {{currency}}\nProcessing fee: {{processing_fee}} {{currency}}", ['side' => ['net_amount', 'processing_fee'], 'side_back' => 'feeaf5', 'pill' => $round('045d66', 'feeaf5', 'af-check-teal'), 'pill_size' => 17]],
        $ids('Approved on: {{decided_date}}'),
        $method('Payout method', 'f0eff2', "\nEstimated processing time: {{processing_time}}"),
        ['steps', "Request submitted\nUnder review\nRequest approved\nPayout pending", ['states' => ['ok', 'ok', 'ok', 'clock']]],
        ['p', 'We’ll email you once your payout has been issued.'],
    ], ['short' => 67]),
    'affiliate_payout_denied' => $mail('af_paydenied', $look('ececee', 'fe046f', '045d66', '045d66'), 'Your Mecarvi affiliate payout request has been denied', 'Affiliate payout request denied', $request, [
        ['p', 'Your payout request has been reviewed and denied. No payment will be issued for this request.'],
        ['payout', "Requested payout: {{amount}} {{currency}}\n{{payout_status}}", ['side_back' => 'ffe9f3', 'pill' => $round('d6080d', 'ffe9f3', 'af-x-red')]],
        $ids('Denied on: {{decided_date}}'),
        $method('Requested payout method', 'efeef1'),
        $reason('Reason for denial', 'ffe5e9', $red, 'e40207'),
        ['steps', "Request submitted\nUnder review\nRequest denied", ['states' => ['ok', 'ok', 'no']]],
        ['p', "Please verify your payout details before submitting a new request.\n{$released} {$dispute}"],
    ], ['short' => 67]),
    'affiliate_payout_cancelled' => $mail('af_paycancelled', $look('eeedf0', 'fe046f', '04646a', '026067'), 'Your Mecarvi affiliate payout request has been cancelled', 'Affiliate payout request cancelled', $request, [
        ['p', 'Your payout request has been cancelled. No payment will be issued for this request.'],
        ['payout', "Requested payout: {{amount}} {{currency}}\n{{payout_status}}", ['side_back' => 'ffe9f3', 'pill' => $round('4f4f54', 'ffe9f3', 'af-x-grey')]],
        $ids('Cancelled on: {{decided_date}}'),
        $method('Requested payout method', 'efeef1'),
        $reason('Reason for cancellation', 'efeef1', '4f4f54', '525458'),
        ['steps', "Request submitted\nRequest cancelled", ['states' => ['ok', 'off']]],
        ['p', $released],
    ], ['short' => 67]),
    'affiliate_payout_issued' => $mail('af_issued', $look('eeedf0', 'fe0368', '035a66', '015660'), 'Your Mecarvi affiliate payout has been issued', 'Affiliate payout successfully issued', $details, [
        ['p', 'Your affiliate payout has been successfully issued. See your payment receipt below.'],
        ['payout', "Net payout issued: {{net_amount}} {{currency}}\n{{payout_status}}", ['pill' => ['ffffff', '015660', 'ffffff', 'af-check-white', 24]]],
        ['sheet', "Payout amount: {{amount}} {{currency}}\nProcessing fee: {{fee_taken}} {{currency}}", ['bottom' => 0, 'rows' => [['cols', ['amount', 'fee_taken'], ['size' => 21]], ['hr', 'b9c0c9']]]],
        ['sheet', "Transaction details\nTransaction ID: {{transaction_id}}\nPayout request ID: {{payout_id}}\nPayout date: {{decided_date}}", ['rows' => [['line', 'text0', ['bold' => true, 'size' => 19, 'ink' => '015660']], ['cols', ['transaction_id', 'payout_id', 'decided_date'], ['size' => 17, 'widths' => [35, 36, 29], 'pad' => '5px 0 0']]]]],
        $method('Payout method', 'ececec'),
        ['p', 'Funds may take additional time to appear in your bank account, depending on your bank.'],
    ], ['short' => 67]),
    'affiliate_payout_failed' => $mail('af_failed', $look('eae8eb', 'fd0265', '026d62', '025c54'), 'Your Mecarvi affiliate payout has failed', 'Your payout couldn’t be completed | TRANSFER FAILED', $details, [
        ['p', 'Your approved affiliate payout could not be transferred to your bank.'],
        ['payout', "Attempted payout: {{net_amount}} {{currency}}\n{{payout_method}}\n{{account_number}}\nPayment not issued", ['side' => ['payout_method', 'account_number'], 'picture' => 'af-bank-white', 'dot' => 'fb0806', 'no_dash' => true]],
        ['note', "Why the transfer failed\n{{reason}}", ['back' => 'fcd4dd', 'ink' => $red, 'picture' => 'af-warn-red', 'line' => 'd99aa6']],
        ['facts', "Transfer details\nPayout request ID: {{payout_id}}\nTransaction ID: {{transaction_id}}\nFailed on: {{decided_date}}\nBank: {{bank_name}}", ['title' => '000000', 'right' => ['decided_date', 'bank_name']]],
        ['facts', "Funds returned to available balance: {{amount}} {{currency}}\nProcessing fee: {{fee_waived}} (not charged)", ['untitled' => true, 'back' => 'd8efec', 'right' => [], 'height' => 32]],
        ['p', 'Review your payout information before submitting another request.'],
    ], ['hero' => 'above', 'second' => 'c60c09']),
    'affiliate_payout_info_required' => $mail('af_info', $look('eaeaec', 'fe046f', '03716b', '035a58'), 'Update your Mecarvi affiliate payout information', 'Update your payout information | Action required', ['Update payout information', 'payout_info_url'], [
        ['p', 'Your affiliate payout information needs to be updated before we can process future payouts.'],
        ['total', 'Current payout information: {{info_status}}', ['back' => '035a58', 'label' => 'ffffff', 'ink' => 'fbe39a', 'size' => 17, 'picture' => 'af-bank-white', 'line' => 'b5d3d1', 'radius' => '9px 9px 0 0', 'bottom' => 0]],
        ['sheet', "Payout method: {{payout_method}}\nBank: {{bank_name}}\nAccount ending: {{account_ending}}\nAccount: {{payout_account}}\nAffiliate ID: {{affiliate_id}}", ['border' => 'b9bfc6', 'radius' => '0 0 9px 9px', 'top' => 0, 'rows' => [['lists', ['payout_method', 'bank_name', 'account_ending', 'payout_account', 'affiliate_id'], ['side' => ['account_ending', 'payout_account', 'affiliate_id'], 'split' => 50]]]]],
        $reason('Reason for update', 'fef5e6', '8f3f06', 'd98e1a'),
        ['note', 'For your security, update your information directly through your affiliate dashboard. Do not send bank details by email.', ['picture' => 'af-shield', 'line' => 'b9c0c9', 'pad' => '4px 8px 6px 4px']],
    ], ['hero' => 'status', 'status' => ['9a4606', 'fff1dd', 'd98e1a', 'af-warn-orange', 24]]),

    'store_credit_issued' => $credit('vt_issued', $vault('bfcbfd', 'fd049c', '025c70'), 'Store Credit has been issued to your Mecarvi Vault', 'Store Credit issued', [
        ['p', 'Store Credit has been issued to your Mecarvi Vault and is available for eligible purchases.'],
        ['vault', "Store Credit issued: {{amount}} {{currency}}\nUpdated Store Credit balance: {{store_credit_balance}} {{currency}}\nCredit expiration date: {{expiry_date}}", ['pink' => 'fcdeed', 'strip' => 'd7f0f3']],
        $facts("Credit details\nCredit ID: {{credit_id}}\nIssued on: {{issued_date}}\nStatus: {{status}}", ['status'], 'dfe6f3', '025c70'),
        $reason('Reason for issuance', 'dfe6f3', 'f7058e', 'fd0699'),
        ['p', 'Use your Store Credit before the expiration date.'],
    ]),
    'store_credit_redeemed' => $credit('vt_redeemed', $vault('c2cffd', 'fd0499', '025c72'), 'Your Store Credit has been redeemed', 'Store Credit redeemed', [
        ['p', 'You’ve successfully redeemed Store Credit toward your recent order.'],
        ['vault', "Amount redeemed: {{amount}} {{currency}}\nRemaining Store Credit balance: {{store_credit_balance}} {{currency}}", ['pink' => 'fcdeed', 'strip' => 'd7f0f3']],
        $facts("Transaction details\nTransaction ID: {{transaction_id}}\nTransaction date: {{transaction_date}}\nTransaction type: {{transaction_type}}\nStatus: {{status}}", ['transaction_type', 'status'], 'dee5f2', '025c72'),
        $bought('2d7d8c', '025c72', 'e4f1f4'),
        $history,
    ]),
    'store_credit_adjusted' => $credit('vt_adjusted', $vault('bdccfd', 'fc048f', '035e78'), 'Your Store Credit balance has been adjusted', 'Store Credit balance adjustment', [
        ['p', 'An adjustment has been made to your Store Credit balance. Please review the details below.'],
        ['vault', "Previous balance: {{previous_balance}} {{currency}}\nAdjustment amount: {{amount}} {{currency}}\nUpdated Store Credit balance: {{store_credit_balance}} {{currency}}\nAdjusted credit expiration date: {{expiry_date}}", ['pink' => 'fbd1e4', 'strip' => 'c4eaf2']],
        $facts("Adjustment details\nAdjustment ID: {{adjustment_id}}\nAdjustment date: {{date}}\nAdjustment type: {{adjustment_type}}\nStatus: {{status}}", ['adjustment_type', 'status'], 'dce2f2', '035e78', ['split_at' => 49]),
        $reason('Reason for adjustment', 'dce2f2', 'f7058e', 'fd0699'),
        $history,
    ]),
    'store_credit_expiring' => $credit('vt_expiring', $vault('bbd1fc', 'fd038c', '025f80'), 'Your Store Credit is expiring soon', 'Store Credit expiration reminder', [
        ['p', 'Some of your Store Credit will expire over the next {{days_left}}. Use it before the respective expiration dates.'],
        ['vault', "Total credit expiring: {{amount}} {{currency}}\nCurrent Store Credit balance: {{store_credit_balance}} {{currency}}", ['pink' => 'fccbde', 'strip' => 'd7f0f3', 'ink' => 'c05d09']],
        ['grid', "Upcoming expirations\nExpiration date | Amount expiring | Days remaining\n{{expiring_credits}}", ['back' => 'f7f7f7', 'border' => 'aeb4bc', 'title' => 'c05d09', 'title_picture' => 'vt-cal-orange', 'head_back' => 'fce4c5', 'rule' => 'b9bec6', 'widths' => [34, 35, 31], 'align' => ['left', 'center', 'center'], 'styles' => [['000000', true], ['c05d09', true], ['c05d09', true]]]],
        ['p', 'Use your expiring Store Credit before the dates shown above.'],
    ]),
    'store_credit_expired' => $credit('vt_expired', $vault('e5e5e5', 'fd0478', '037465'), 'Some of your Store Credit has expired', 'Store Credit expired', [
        ['p', 'Some of your Store Credit has expired and is no longer available for use. Your Store Credit balance has been updated.'],
        ['vault', "Credit amount expired: {{amount}} {{currency}}\nRemaining Store Credit balance: {{store_credit_balance}} {{currency}}\nExpiration date | Amount expired | Expiration transaction ID\n{{expired_credits}}", ['pink' => 'fdd2e3', 'strip' => 'fedbe5', 'ink' => 'c10c03']],
        ['p', 'Your remaining Store Credit is available for eligible purchases.'],
    ]),
    'store_credit_reversed' => $credit('vt_reversed', $vault('e8e7ea', 'fe046f', '046764'), 'Your Store Credit transaction has been reversed', 'Store Credit transaction reversed', [
        ['p', 'A previous Store Credit transaction has been reversed. Your balance has been updated to reflect this correction.'],
        ['vault', "Amount reversed: {{amount}} {{currency}}\nUpdated Store Credit balance: {{store_credit_balance}} {{currency}}", ['pink' => 'fcd3e1', 'strip' => 'd7f0f3', 'ink' => 'c10c03']],
        $facts("Reversal details\nReversal ID: {{reversal_id}}\nReversal date: {{date}}\nReversal type: {{reversal_type}}\nOriginal transaction ID: {{original_transaction_id}}\nOriginal transaction date: {{original_date}}\nStatus: {{status}}", ['original_transaction_id', 'original_date', 'status'], 'e0e4e9', '046764', ['split_at' => 45]),
        $reason('Reason for reversal', 'e0e4e9', 'f7056c', 'fe046f'),
        $history,
    ]),
    'store_credit_refund_credited' => $credit('vt_refund', $vault('e9e8eb', 'fe0477', '046a66'), 'Your Store Credit refund has been credited', 'Store Credit refund credited', [
        ['p', 'Your refund has been credited to your Store Credit balance and is available for eligible purchases.'],
        ['vault', "Refund amount: {{amount}} {{currency}}\nUpdated Store Credit balance: {{store_credit_balance}} {{currency}}\nRefunded credit expiration date: {{expiry_date}}", ['pink' => 'fcd8e4', 'strip' => 'daeced']],
        $facts("Refund details\nRefund type: {{refund_type}}\nRefund date: {{date}}\nRefund reference ID: {{refund_reference}}\nStatus: {{status}}", ['refund_reference', 'status'], 'e2e6eb', '046a66', ['split_at' => 45]),
        $bought('2d7d7b', '046a66', 'deebee'),
        $reason('Reason for refund', 'e2e6eb', 'f70576', 'fe0477'),
        $history,
    ]),
];
