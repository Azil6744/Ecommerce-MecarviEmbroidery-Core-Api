<?php

/* The approved designs of the Mecarvi Vault, Mecarvi Cash, pickup, production, refund and delivery emails. See designs.php. */

$colors = fn (string $page, string $pink, string $teal, array $more = []) => $more + [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $teal, 'grey' => 'eff1f5', 'bold_hi' => true, 'rule' => true, 'bold_link' => true, 'bold_footer' => 'last', 'foot' => 'b9c0c9',
];
$mail = fn (string $art, array $colors, string $subject, string $heading, ?array $button, array $blocks, array $more = []) => $more + ['art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading]
    + ($button ? ['button' => $button] : []) + ['place' => 'beside', 'blocks' => $blocks, 'hero' => 'right'];
$vault = ['View Mecarvi Vault', 'vault_url'];
$support = ['Contact support', 'support_url'];
$order = ['View order details', 'order_url'];
$help = 'Need assistance? [Contact support]({{support_url}}).';

/* ------------------------------------------------------------------ Mecarvi Cash */
$cash = fn (string $art, array $colors, string $subject, string $heading, array $blocks) => $mail($art, $colors + ['note_bold' => true], $subject, $heading, $vault, [...$blocks, ['p', 'View your transaction history in Mecarvi Vault.']], ['hero' => null]);
$ends = ['bold_footer' => 'all', 'foot' => '8d9cc4'];
$facts = fn (string $text, array $right, string $back, string $title, array $more = []) => ['sheet', $text, $more + ['back' => $back, 'pad' => '10px 14px 12px 18px', 'rows' => [
    ['line', 'text0', ['bold' => true, 'size' => 19, 'ink' => $title]],
    ['lists', ['transaction_id', 'adjustment_id', 'refund_type', 'transaction_date', 'date', 'refund_reference', 'transaction_type', 'adjustment_type', 'status'], ['side' => $right, 'split' => $more['split_at'] ?? 51, 'line' => '8f9bb0', 'stacked' => $more['stack'] ?? false, 'teal' => ['status' => $title]]],
]]];
$bought = fn (string $border, string $ink, string $back) => ['sheet', "Order details\nOrder number: {{order_number}}\nOrder date: {{order_date}}\nOrder total: {{order_total}} {{currency}}", ['border' => $border, 'pad' => '9px 10px 10px', 'need' => 'order_number', 'rows' => [
    ['line', 'text0', ['bold' => true, 'size' => 21, 'ink' => $ink, 'small' => 'vt-bag']], ['cols', ['order_number', 'order_date', 'order_total'], ['size' => [17, 17, 21], 'strong' => [true, true, true], 'widths' => [39, 28, 33], 'boxes' => [2 => $back], 'line' => '6f9ba4', 'unit' => $ink]],
]]];
$reason = fn (string $title, string $back, string $ink, string $edge, string $value = 'reason') => ['note', "{$title}\n{{{$value}}}", ['back' => $back, 'ink' => $ink, 'edge' => $edge, 'edge_width' => 7]];

/* ------------------------------------------------------------------ orders */
$place = fn (string $view, bool $line = false) => ['place', "Pickup location\n{{pickup_location_name}}\n{{pickup_address}}" . ($view === 'mint' ? '' : "\nPickup hours: {{pickup_hours}}"), ['view' => $view, 'line' => $line]];
$refunds = fn (bool $full) => implode("\n", array_map(fn ($l) => $full ? $l : preg_replace('/^([^|]*\|[^|]*)\|.*$/', '$1', $l), [
    '{{card_name}}: {{card_refund}} {{currency}} | Issued • Bank processing | Posting time depends on your card issuer.',
    'PayPal: {{paypal_refund}} {{currency}} | Sent to your PayPal account | Available when PayPal has processed it',
    'Bank transfer: {{bank_refund}} {{currency}} | Issued • Bank processing | Posting time depends on your bank.',
    '{{other_method}}: {{other_refund}} {{currency}} | Issued',
    'Mecarvi Cash: {{cash_refund}} {{currency}} | Credited to your Mecarvi Vault | Available now',
    'Store Credit: {{store_credit_refund}} {{currency}} | Credited to your Mecarvi Vault | Available now',
    '{{gift_card_name}}: {{gift_card_refund}} {{currency}} | Restored to your gift card | Available now',
    '{{voucher_name}}: {{voucher_refund}} {{currency}} | Restored to your voucher | {{voucher_note}}',
]));
$packages = fn (string $title, string $head, string $button, array $o) => ['packages', "{$title}\n{$head}\nPackage {{package_number}} of {{package_total}}\nTracking number: {{tracking_number}}\n[{$button}]({{package_url}})", $o + ['rows' => 'packages', 'view' => 'list']];
$ids = fn (string $text, string $right, array $more = []) => ['ids', $text, $more + ['right' => [$right], 'line' => true, 'size' => 21, 'width' => 292]];
$small = fn (string $text) => ['lines', $text, ['italic' => true, 'plain' => true]];
$light = 'f1f4fb';
$slanted = ['slanted_help' => true];

return [
    /* -------------------------------------------------------------- Mecarvi Vault */
    'vault_enabled' => $mail('va_enabled', $colors('b6c9fc', 'fd04a3', '055040', ['bold_footer' => 'all', 'note_bold' => true, 'foot' => '6f747c']), 'Your Mecarvi Vault has been re-enabled', 'Mecarvi Vault re-enabled', $vault, [
        ['p', 'Your Mecarvi Vault has been successfully re-enabled. You can now use your Mecarvi Cash and Store Credit again.'],
        ['safe', "Vault status: {{vault_status}}\nMecarvi Cash balance: {{mecarvi_cash_balance}} {{currency}}\nStore Credit balance: {{store_credit_balance}} {{currency}}\nRe-enabled on: {{enabled_date}}\nVault account number: {{vault_number}}"],
        ['p', 'Your balances are available for eligible purchases.'],
    ], ['hero' => null]),
    'vault_closed' => $mail('va_closed', $colors('f3f4fb', 'fd07a0', '07574a'), 'Your Mecarvi Vault has been permanently closed', 'Mecarvi Vault closed', $support, [
        ['p', '**Your Mecarvi Vault has been permanently closed following an account review.**'],
        ['ledger', "Vault status: {{vault_status}}\nClosed on: {{closed_date}}\nVault account number: {{vault_number}}\nReason for closure: {{reason}}"],
        ['tiles', "Balances at closure\nMecarvi Cash: {{mecarvi_cash_balance}} {{currency}}\nStore Credit: {{store_credit_balance}} {{currency}}", ['backs' => ['e2f7f2', 'fde2ed']]],
        ['explain', "What happens next?\nRemaining balances: Balances eligible for forfeiture under the Vault terms will be forfeited. Any required refunds will be handled separately.\nVault access: Your Vault is permanently closed and cannot be reopened or reactivated. Deposits and redemptions are disabled.\nNew accounts: Creating a new account to bypass this closure is prohibited. Linked accounts may be flagged for review.", ['pictures' => ['va-coins', 'va-lock', 'va-person']]],
        ['p', 'If you believe this decision was made in error, contact our support team.'],
    ], ['place' => 'right', 'footer' => 'Mecarvi Embroidery']),
    'vault_disabled' => $mail('va_disabled', $colors('ebebeb', 'f4038d', '02563e', ['note_bold' => true]), 'Your Mecarvi Vault has been disabled', 'Mecarvi Vault disabled', $support, [
        ['p', 'Your Mecarvi Vault has been disabled. Your existing Mecarvi Cash and Store Credit balances remain in your Vault but cannot be used until it is re-enabled.'],
        ['halt', "Vault status: {{vault_status}}\nDisabled on: {{disabled_date}}\nVault account number: {{vault_number}}"],
        ['cause', "Reason for disabling\n{{reason}}\n{{review_note}}", ['picture' => 'or-warn-red2', 'back' => 'fce7e7', 'ink' => 'b20300', 'line' => 'b20300']],
        ['tiles', "Vault balances\nMecarvi Cash balance: {{mecarvi_cash_balance}} {{currency}}\nStore Credit balance: {{store_credit_balance}} {{currency}}", ['stacked' => true, 'bar' => 'f4038d', 'backs' => ['e2f3ee', 'fbe8ef']]],
        ['p', 'If you believe this is an error, please contact our support team.'],
    ], ['footer' => 'Mecarvi Embroidery']),
    'vault_opened' => $mail('va_welcome', $colors('f9f8fd', 'fd059f', '015a4c'), 'Your Mecarvi Vault is open and active', 'Welcome to your Mecarvi Vault', $vault, [
        ['p', 'Your Mecarvi Vault has been automatically opened and activated with your new Mecarvi account.'],
        ['welcome', "MECARVI VAULT\n{{vault_status}}\nVault account number: {{vault_number}}\nOpened on: {{opened_date}}"],
        ['tiles', "Starting balances\nMecarvi Cash: {{mecarvi_cash_balance}} {{currency}}\nStore Credit: {{store_credit_balance}} {{currency}}", ['backs' => ['e0f5f3', 'fee1ef'], 'note' => 'va-receipt', 'line' => ['8fc4bd', 'e8a9cb']]],
        ['p', 'Add Mecarvi Cash, use eligible balances toward purchases and view your transaction history.'],
    ]),

    /* -------------------------------------------------------------- Mecarvi Cash */
    'cash_adjusted' => $cash('mc_adjusted', $colors('c8d1fb', 'fd02a2', '055d71', $ends + ['panel' => '04596f']), 'Your Mecarvi Cash balance has been adjusted', 'Mecarvi Cash balance adjustment', [
        ['p', 'An adjustment has been made to your Mecarvi Cash balance. Please review the details below.'],
        ['cash', "Previous balance: {{previous_balance}} {{currency}}\nAdjustment amount: {{amount}} {{currency}}\nUpdated Mecarvi Cash balance: {{mecarvi_cash_balance}} {{currency}}"],
        $facts("Adjustment details\nAdjustment ID: {{adjustment_id}}\nAdjustment date: {{date}}\nAdjustment type: {{adjustment_type}}\nStatus: {{status}}", ['adjustment_type', 'status'], 'e2e5f1', '055d71', ['split_at' => 48, 'pad' => '10px 4px 12px 18px']),
        $reason('Reason for adjustment', 'e2e5f1', '055d71', '067a97'),
    ]),
    'cash_refund_credited' => $cash('mc_refund', $colors('c0ccfc', 'fc0299', '026173', $ends + ['panel' => '016170']), 'Your Mecarvi Cash refund has been credited', 'Mecarvi Cash refund credited', [
        ['p', 'Your refund has been credited to your Mecarvi Cash balance and is available for eligible purchases.'],
        ['cash', "Refund amount: {{amount}} {{currency}}\nUpdated Mecarvi Cash balance: {{mecarvi_cash_balance}} {{currency}}"],
        $facts("Refund details\nRefund type: {{refund_type}}\nRefund date: {{date}}\nRefund reference ID: {{refund_reference}}\nStatus: {{status}}", ['refund_reference', 'status'], 'e6e9f3', '026173', ['split_at' => 43]),
        $bought('9fb0bd', '026173', 'd5f0f2'),
        $reason('Reason for refund', 'e5e7f2', '026173', '055968'),
    ]),
    'cash_redeemed' => $cash('mc_redeemed', $colors('bbc9fd', 'fd038c', '035f6b', $ends + ['panel' => '02606c']), 'Your Mecarvi Cash has been redeemed', 'Mecarvi Cash redeemed', [
        ['p', 'You’ve successfully redeemed Mecarvi Cash toward your recent order.'],
        ['cash', "Amount redeemed: {{amount}} {{currency}}\nRemaining Mecarvi Cash balance: {{mecarvi_cash_balance}} {{currency}}"],
        $facts("Transaction details\nTransaction ID: {{transaction_id}}\nTransaction date: {{transaction_date}}\nTransaction type: {{transaction_type}}\nStatus: {{status}}", ['transaction_type', 'status'], 'edeff3', '035f6b'),
        $bought('b5bcc5', '035f6b', 'e3f7f7'),
    ]),
    'cash_credited' => $cash('mc_credited', $colors('bbc9fd', 'fc0397', '054b3c', $ends + ['panel' => '024032']), 'Mecarvi Cash has been credited to your Vault', 'Mecarvi Cash credited', [
        ['p', 'Mecarvi Cash has been credited to your Vault. Your updated balance is available for eligible purchases.'],
        ['cash', "Amount credited: {{amount}} {{currency}}\nUpdated Mecarvi Cash balance: {{mecarvi_cash_balance}} {{currency}}"],
        $facts("Transaction details\nTransaction ID: {{transaction_id}}\nTransaction date: {{transaction_date}}\nTransaction type: {{transaction_type}}\nStatus: {{status}}", ['transaction_type', 'status'], 'edeff3', '054b3c', ['stack' => true]),
    ]),

    /* -------------------------------------------------------------- order pickup */
    'order_pickup_reminder' => $mail('or_reminder', $colors($light, 'eb077b', '03594a'), 'Reminder: Your Mecarvi order is ready for pickup', 'Order pickup reminder', $order, [
        ['p', 'Your order is ready and awaiting collection. Please pick it up by the deadline below.'],
        ['pickby', "Pickup deadline: {{pickup_deadline_day}}\n{{days_left}} remaining"],
        ['facts3', "Order number: {{order_number}}\nOrder date: {{order_date}}\nReady since: {{ready_since}}"],
        $place('strip'),
        ['p', 'Please have your order number ready when you arrive. If you need more time, contact support before the deadline.'],
    ]),
    'order_pickup_overdue' => $mail('or_overdue', $colors($light, 'ed047c', '035247'), 'Your Mecarvi order pickup is overdue', 'Order pickup overdue', $order, [
        ['p', 'Your order is still awaiting collection, and the pickup deadline has passed.'],
        ['ids', "Order number: {{order_number}}\nOrder date: {{order_date}}", ['right' => ['order_date'], 'back' => 'edeff3', 'size' => 21, 'bold' => false, 'label' => '33383f']],
        ['overdue', "{{days_overdue}} overdue\nReady since: {{ready_since}}\nPickup deadline: {{pickup_deadline}}"],
        $place('columns'),
        ['p', 'Please collect your order as soon as possible. If you need more time, contact support to arrange collection.'],
    ]),
    'order_picked_up' => $mail('or_picked', $colors($light, 'ef057b', '02533c'), 'Your Mecarvi order has been picked up', 'Order picked up', $order, [
        ['p', 'Your order has been collected successfully. Your pickup is complete.'],
        ['picked', "ORDER NUMBER: {{order_number}}\n{{pickup_status}}\nOrder date: {{order_date}}\nPicked up on: {{picked_up_at}}"],
        ['people', "Picked up by: {{picked_up_by}}\nItems collected: {{items_collected}}", ['pictures' => ['picked_up_by' => 'or-person', 'items_collected' => 'or-box']]],
        $place('mint'),
        ['p', 'If you do not recognize this pickup, please contact support.'],
    ]),
    'order_ready_for_pickup' => $mail('or_ready', $colors($light, 'f60785', '03574b', ['panel' => '025649']), 'Your Mecarvi order is ready for pickup', 'Order ready for pickup', $order, [
        ['p', 'Your order is ready for collection at the pickup location below.'],
        ['ready', "Order number: {{order_number}}\n{{pickup_status}}\nOrder date: {{order_date}}\nReady on: {{ready_since}}\nPick up by: {{pickup_deadline}}"],
        $place('columns', true),
        ['p', 'Please have your order number ready when you arrive.'],
        ['p', 'If you are unable to collect your order by the pickup deadline, please contact our support team.'],
    ], ['after' => 1]),

    /* -------------------------------------------------------------- order production */
    'order_in_production' => $mail('or_started', $colors($light, 'fc0687', '015c4d'), 'Your Mecarvi order is now in production', 'Order production started', $order, [
        ['p', 'Production has started on your order. We’re now working on your custom embroidery.'],
        ['basket', "Order number: {{order_number}}\nOrder date: {{order_date}}"],
        ['machine', "{{production_status}}\nProduction started on: {{production_started}}\nEstimated completion: {{production_estimate}}"],
        ['track', "Order confirmed\nIn production\nProduction completed", ['look' => [['or-done', '000000'], ['or-blue', '1238d6'], ['or-next', '55585f']], 'bars' => ['0b7a5c', 'c3c6ca']]],
        ['p', 'No action is required at this time. We’ll notify you when production is complete or if your estimated completion date changes.'],
    ]),
    'order_production_completed' => $mail('or_made', $colors($light, 'fe048d', '03614a', ['panel' => '025947']), 'Your Mecarvi order has completed production', 'Order production completed', $order, [
        ['p', 'Your order has successfully completed production and is moving to the next stage of fulfillment.'],
        ['finished', "Order number: {{order_number}}\n{{production_status}}\nOrder date: {{order_date}}\nProduction completed on: {{production_completed}}"],
        ['lines', 'Fulfillment method: **{{fulfillment_method}}**', ['plain' => true]],
        ['path', 'Production completed | {{next_stage}}'],
        ['p', 'No action is required at this time. We’ll notify you once your order has shipped.'],
    ]),
    'order_delayed' => $mail('or_delayed', $colors($light, 'fc048f', '025b4b', ['panel' => '025849']), 'Production delay for your Mecarvi order', 'Order production delayed', $order, [
        ['p', 'We’re sorry, but your order requires additional production time. Your estimated completion date has been updated.'],
        ['basket', "Order number: {{order_number}}\nOrder date: {{order_date}}\n{{production_status}}"],
        ['schedule', "Production schedule\nOriginal estimated completion: {{original_estimate}}\nRevised estimated completion: {{revised_estimate}}"],
        ['cause', "Reason for delay\n{{delay_reason}}\nDelay affects: {{delay_affects}}", ['picture' => 'or-warn', 'back' => 'fdebcf', 'line' => 'c79a57', 'rule' => 'd9b778']],
        ['p', 'No action is required at this time. We’ll notify you when production is complete and provide updated shipping or pickup details, if applicable.'],
    ]),

    /* -------------------------------------------------------------- order refunds */
    'order_refunded' => $mail('or_refunded', $colors($light, 'fd057f', '005a43', ['panel' => '035943']), 'Your Mecarvi order refund has been issued', 'Order refund issued', ['View order', 'order_url'], [
        ['p', 'Your order refund has been issued to your original payment methods.'],
        ['ids', "Order number: {{order_number}}\nOrder date: {{order_date}}\nRefund reference ID: {{refund_reference}}\nRefund date: {{refund_date}}", ['right' => ['refund_reference', 'refund_date'], 'back' => 'eff1f5', 'ink' => '005a43', 'size' => 21, 'radius' => '0']],
        ['breakdown', "Total refund value: {{refund_total}} {{currency}}\n{{refund_type}}\nRefund breakdown\n" . $refunds(true)],
        ['note', "Reason for refund\n{{reason}}", ['back' => 'fee1ef', 'ink' => '000000', 'radius' => '9px']],
        ['p', $help],
    ], $slanted + ['footer' => 'Mecarvi Embroidery']),
    'order_refund_failed' => $mail('or_failed', $colors($light, 'ff037c', '02593b'), 'Part of your Mecarvi order refund failed', 'Order refund failed', ['View order', 'order_url'], [
        ['p', 'We were unable to complete part of your order refund.'],
        ['missing', "Amount not refunded: {{failed_amount}} {{currency}}\n{{failed_method}}\n{{refund_status}}\nReason for failure: {{reason}}"],
        ['ids', "Order number: {{order_number}}\nTotal refund requested: {{refund_total}} {{currency}}\nRefund reference ID: {{refund_reference}}\nFailed on: {{failed_date}}", ['right' => ['refund_reference', 'failed_date'], 'ink' => '02593b', 'size' => 21, 'width' => 236, 'space' => 20]],
        ['paidback', "Successfully refunded\n" . $refunds(false)],
        ['note', "What happens next?\nWe’ll review the failed refund and notify you of the next steps. You do not need to submit another refund request.", ['back' => 'f0eff2', 'ink' => '000000', 'bar' => 'ff037c', 'pad' => '10px 14px 11px 9px']],
        ['p', $help],
    ], $slanted + ['footer' => 'Mecarvi Embroidery']),

    /* -------------------------------------------------------------- order shipping and delivery */
    'order_delivered' => $mail('or_delivered', $colors($light, 'fd057f', '03593f', ['panel' => '02593b']), 'Your Mecarvi order has been delivered', 'Order delivered', null, [
        ['p', 'Your order has been delivered successfully.'],
        ['thanks', "We hope you **enjoyed** your order!\nThank you for choosing Mecarvi Embroidery,\nShop with us again for your next custom embroidery needs."],
        ['arrived', "Order number: {{order_number}}\nDelivered on: {{delivered_at}}\nPackages delivered: {{packages_count}}"],
        ['mint', "Delivery address: {{shipping_address}}\nSigned for by: {{signed_by}}", ['back' => 'e8faef']],
        ['coupon', "ENJOY\n{{coupon_discount}} OFF\nYOUR NEXT ORDER\nUse code: THANKYOU5\nat checkout.", ['rows' => 'order_number']],
        $small('If you have not received your order, please [contact support]({{support_url}}).'),
    ], ['footer' => 'Mecarvi Embroidery']),
    'order_shipped' => $mail('or_shipped', $colors($light, 'ed0779', '015642', ['panel' => '025240']), 'Your Mecarvi order has shipped', 'Order shipped', null, [
        ['p', 'Your order has shipped and is on its way to you.'],
        ['shipped', "Order number: {{order_number}}\nOrder date: {{order_date}}\nShipped on: {{shipped_date}}\nEstimated delivery: {{estimated_delivery}}"],
        $packages('Shipment tracking', 'Carrier & service: {{carrier_service}}', 'Track package', ['view' => 'card']),
        ['cause', "Signature required\nSomeone must be available to sign for delivery.", ['picture' => 'or-pen-brown', 'back' => 'fbf0c8', 'ink' => '4b2200', 'text' => '4b2200', 'need' => 'signature_required']],
        ['mint', "Shipping address: {{shipping_address}}\nItems shipped: {{items_shipped}}", ['back' => 'e4f8ed']],
        $small('Delivery estimates may change based on carrier updates.'),
    ]),
    'order_out_for_delivery' => $mail('or_out', $colors($light, 'f8087f', '00593f', ['panel' => '00503a']), 'Your Mecarvi order is out for delivery', 'Order out for delivery', null, [
        ['p', 'Your order is out for delivery and is expected to arrive today.'],
        $ids("Order number: {{order_number}}\nOut for delivery since: {{out_since}}", 'out_since'),
        ['today', "Expected delivery today\n{{expected_day}}\nEstimated delivery window: {{delivery_window}}\nDelivery address: {{shipping_address}}\nSignature required: Someone must be available to sign for delivery."],
        $packages('Package tracking', '{{carrier_service}} • {{packages_count}} packages out for delivery', 'Track package', ['boxed' => true]),
        $small('Delivery times are estimates and may change.'),
    ]),
    'order_delivery_failed' => $mail('or_unable', $colors($light, 'fd067d', '015635'), 'Delivery attempt unsuccessful for your Mecarvi order', 'Unable to deliver', null, [
        ['p', 'The carrier was unable to deliver your order during the latest delivery attempt.'],
        $ids("Order number: {{order_number}}\nAttempted on: {{attempted_at}}", 'attempted_at'),
        ['cause', "Reason for unsuccessful delivery\n{{reason}}\nPackages affected: {{packages_count}}", ['picture' => 'or-warn-red2', 'back' => 'fee5e6', 'ink' => '840507', 'edge' => 'e50111', 'count' => 'packages_count', 'line2' => 'd98b8e']],
        ['next', "What happens next?\nNext delivery attempt (estimated): {{next_attempt}}\nDelivery address: {{shipping_address}}"],
        ['note', 'Please ensure someone is available to sign for delivery. Check the carrier for available delivery options.', ['back' => 'f9edd1', 'keep_labels' => true]],
        $packages('Affected packages', '{{carrier_service}}', 'Track package', []),
    ], $slanted + ['footer' => $help . "\nMecarvi Embroidery"]),
    'order_returning_to_sender' => $mail('or_returning', $colors($light, 'fc057a', '00593f'), 'Your Mecarvi order is returning to sender', 'Order returning to sender', null, [
        ['p', 'The carrier was unable to complete delivery and is returning your shipment to Mecarvi Embroidery.'],
        ['ids', "Order number: {{order_number}}\nReturn initiated: {{return_started_at}}", ['right' => ['return_started_at'], 'size' => 21, 'width' => 292]],
        ['backway', "Original delivery address: {{shipping_address}}\nReturning to: Mecarvi Embroidery\nEstimated return to sender: {{return_estimate}}"],
        ['cause', "Reason for return\n{{reason}}", ['picture' => 'or-warn', 'back' => 'fdf3d2', 'ink' => '913806', 'line' => 'd9a94f']],
        ['cause', "What happens next?\nOnce the shipment is received, we’ll review the order and confirm available reshipment or refund options. No action is needed while the shipment is returning.", ['picture' => 'or-info', 'back' => 'e4f2ee', 'line' => '6fb5a0']],
        $packages('Return tracking', '{{carrier_service}} • {{packages_count}} packages returning', 'Track return', []),
    ], $slanted + ['footer' => $help . "\nMecarvi Embroidery"]),
    'order_returned_to_sender' => $mail('or_returned', $colors($light, 'ff037c', '005f4a', ['panel' => '025e48']), 'Your Mecarvi order has been returned to sender', 'Order returned to sender', null, [
        ['p', 'Your returned shipment has been received back by Mecarvi Embroidery.'],
        $ids("Order number: {{order_number}}\nReturn initiated: {{return_started}}", 'return_started'),
        ['received', "Received by Mecarvi\nReceived on: {{received_day}}\nPackages received: {{packages_count}}"],
    ], $slanted + ['footer' => $help . "\nMecarvi Embroidery"]),
    'order_delivery_delayed' => $mail('or_late', $colors($light, 'fe0481', '025f3b', ['panel' => '005c46']), 'Your Mecarvi order delivery has been delayed', 'Order delivery delayed', null, [
        ['p', 'We’re sorry, your shipment has been delayed in transit. The delivery estimate has changed.'],
        ['moved', "Previous estimated delivery: {{original_estimate}}\nRevised estimated delivery: {{revised_estimate}}"],
        ['ids', "Order number: {{order_number}}\nCarrier update: {{updated_at}}", ['right' => ['updated_at'], 'size' => 21, 'width' => 292]],
        ['cause', "Reason for delay\n{{delay_reason}}", ['picture' => 'or-clock-warn', 'back' => 'fdf0cc', 'ink' => '8e2e03', 'line' => 'd9a94f']],
        $packages('Package tracking', '{{carrier_service}} • {{packages_count}} packages affected', 'Track package', []),
        ['p', 'No action is needed at this time. Delivery estimates may change based on carrier updates.'],
    ], $slanted + ['footer' => $help . "\nMecarvi Embroidery"]),
];
