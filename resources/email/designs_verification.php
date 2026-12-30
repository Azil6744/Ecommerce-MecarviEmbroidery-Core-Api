<?php

/* The approved designs of the order verification, order hold, order intake and review emails. See designs.php. */

$colors = fn (string $pink, string $teal, array $more = []) => $more + [
    'page' => 'fdfdfd', 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $teal, 'label' => $teal, 'grey' => 'eceef0', 'bold_hi' => true, 'rule' => true, 'bold_link' => true, 'strong_link' => true, 'bold_footer' => 'last', 'foot' => 'a9b7dc',
];
$mail = fn (string $art, array $colors, string $subject, string $heading, array $button, array $blocks, array $more = []) => $more + [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'button' => $button, 'place' => 'beside', 'blocks' => $blocks, 'hero' => 'right', 'small_icon' => true, 'footer' => 'Mecarvi Embroidery',
];
$order = ['View order', 'order_url'];
$waiting = ['pills' => ['verification_status' => ['5e2900', 'fbd18a', 'fbd18a']]];
$ids = "Order number: {{order_number}}\nOrder date: {{order_date}}";
$help = 'Need assistance? [Contact support.]({{support_url}})';
$cancel = 'If the required verification information is not received by the deadline, your order may be cancelled.';

return [
    /* -------------------------------------------------------------- order verification */
    'order_verification_required' => $mail('ov_required', $colors('fd0679', '024d44'), 'Verification required for your Mecarvi order', 'Order verification required', ['Verify order', 'verification_url'], [
        ['p', 'We need to verify your order details before your order can proceed.'],
        ['columns', "{$ids}\nVerification status: {{verification_status}}", $waiting + ['back' => 'eef0f2', 'line' => 'a9b4cf', 'light' => ['order_date']]],
        ['task', "Complete your verification\nSign in to your Mecarvi account and submit the requested verification information.\nSubmit by: {{deadline_date}}", ['view' => 'card', 'holds_button' => true, 'keep' => true]],
        ['after', "What happens next?\nYour order remains on hold until verification is approved. We’ll notify you once the review is complete.\n{$cancel}", ['ink' => '000000', 'size' => 23, 'picture' => 'ov-lock', 'bar' => 'teal', 'bar_width' => 4]],
        ['p', 'Need more time or assistance? [Contact support.]({{support_url}})'],
    ], ['place' => 'panel']),
    'order_verification_reminder' => $mail('ov_reminder', $colors('fd067a', '024f45'), 'Reminder: Verify your Mecarvi order', 'Order verification reminder', ['Verify order', 'verification_url'], [
        ['p', 'This is a reminder to complete the required verification for your order before the deadline.'],
        ['columns', "Order number: {{order_number}}\nVerification requested on: {{requested_date}}", ['line' => 'c3c9dc', 'open' => true, 'light' => ['requested_date'], 'space' => 28]],
        ['due', "VERIFICATION DEADLINE\n{{verification_status}}\n{{deadline_date}}"],
        ['task', "Complete your verification\nSign in to your Mecarvi account and submit the requested verification information.", ['view' => 'wide', 'holds_button' => true]],
        ['after', "Order on hold\nYour order will remain on hold until verification is approved.\n{$cancel}", ['ink' => '000000', 'size' => 23, 'bar' => 'teal', 'bar_width' => 4]],
        ['p', 'Need more time? [Contact support]({{support_url}}) before the deadline.'],
    ], ['place' => 'panel']),
    'order_verification_more_info' => $mail('ov_info', $colors('fd0374', '024d44'), 'Additional information needed to verify your Mecarvi order', 'Order verification: | Additional information required', ['Continue verification', 'verification_url'], [
        ['p', 'We’ve reviewed your verification submission and need additional information to complete the review.'],
        ['columns', "{$ids}\nVerification status: {{verification_status}}", $waiting + ['back' => 'eef0f4', 'line' => 'a9b4cf', 'light' => ['order_date']]],
        ['asked', "Verification information requested\n{{requested_name}}\nNote from our team: {{review_note}}", ['rows' => 'requested_information']],
        ['task', "Respond by: {{deadline_date}}\nSubmit the requested information securely through your Mecarvi account.", ['view' => 'date', 'holds_button' => true, 'keep' => true]],
        ['after', "What happens next?\nYour order remains on hold until verification is approved.\nIf the requested information is not received by the deadline, your order may be cancelled.", ['back' => 'e6f4f4', 'bar' => 'pink', 'bar_width' => 7, 'space' => 0, 'radius' => 8]],
        ['p', $help],
    ], ['place' => 'panel', 'second' => '000000']),
    'order_verification_approved' => $mail('ov_approved', $colors('fd077b', '02493b', ['button_radius' => 0]), 'Your Mecarvi order verification has been approved', 'Order verification approved', $order, [
        ['p', 'Your order verification has been successfully reviewed and approved.'],
        ['passed', "Verification status: {{verification_status}}\nApproved on: {{verified_at}}\n{$ids}"],
        ['after', "What happens next?\nYour order can now move forward for processing. No further verification action is required.\nWe’ll keep you updated as your order progresses.", ['back' => 'e9f9f9', 'bar' => 'teal', 'holds_button' => true, 'radius' => 0]],
        ['p', $help],
    ], ['place' => 'panel']),
    'order_verification_declined' => $mail('ov_declined', $colors('fd0481', '024a3e', ['button_radius' => 0]), 'Your Mecarvi order verification has been declined', 'Order verification declined', $order, [
        ['p', 'Following our review, we were unable to approve the verification for your order.'],
        ['columns', $ids, ['line' => 'c5cad1', 'space' => 28, 'size' => 19]],
        ['refused', "Reason for decline: {{decline_reason}}\nOrder status: {{order_status}}\nCancelled on: {{order_cancelled_at}}"],
        ['after', "What happens next?\nNo further verification action is required.\nIf payment was collected, you’ll receive a separate refund notification once the refund is issued. If no payment was collected, no refund is required.", ['back' => 'e9f3f2', 'edge' => '019376', 'between' => '9db0b0']],
        ['p', 'If you believe this decision was made in error, [contact support.]({{support_url}})'],
    ]),
    'order_verification_expired' => $mail('ov_expired', $colors('fc037b', '014c43', ['button_radius' => 0]), 'Your Mecarvi verification deadline has expired', 'Order verification deadline expired', $order, [
        ['p', 'The required verification for your order was not completed by the deadline.'],
        ['columns', $ids, ['back' => '014e44', 'radius' => 0, 'line' => 'ffffff', 'label' => 'ffffff', 'ink' => 'ffffff', 'label_bold' => false, 'size' => 23, 'space' => 30]],
        ['missed', "Verification deadline: {{deadline_date}}\nOrder status: {{order_status}}\nOn hold since: {{on_hold_since}}"],
        ['after', "What happens next?\nYour order stays on hold and will not be processed without verification.\nIf you still want this order, contact our support team to complete the verification. You can also ask them to cancel the order.", ['under' => 230]],
        ['p', 'Questions about your order? [Contact support.]({{support_url}})'],
    ]),

    /* -------------------------------------------------------------- order hold */
    'order_on_hold' => $mail('oh_hold', $colors('fd067a', '045445', ['button_pad' => '11px 18px']), 'Your Mecarvi order is on hold', 'Order on hold', $order, [
        ['p', 'Your order is temporarily on hold because an item is currently out of stock.'],
        ['columns', "{$ids}\nOn hold since: {{on_hold_since}}", ['back' => 'e2f4f3', 'line' => '6f9b98', 'radius' => 11]],
        ['affected', "Affected item\n{{item_name}}\n{{item_options}}\nUnavailable quantity: {{unavailable_quantity}}\nEstimated restock: {{restock_date}}", ['need' => 'item_name']],
        ['why', "Reason for the hold: {{hold_type}}\n{{hold_details}}\nExpected to continue: {{hold_until}}", ['need' => 'hold_type']],
        ['after', "What happens next?\nWe’ll resume processing once the item is available and notify you of any revised completion estimate.\nNo action is required if you prefer to wait.\nAction needed from you: {{customer_action}}", ['back' => 'f2f4f5', 'bar' => 'pink', 'bar_width' => 7, 'keep' => true]],
        ['p', 'Prefer not to wait? [Contact support]({{support_url}}) to discuss available alternatives or cancellation options.'],
    ]),
    'order_hold_released' => $mail('oh_released', $colors('fb0679', '02513f'), 'Your Mecarvi order hold has been released', 'Order hold released', $order, [
        ['p', 'The item that was holding your order is back in stock, and your order can now proceed.'],
        ['released', "{$ids}\nHold released on: {{hold_released_at}}"],
        ['restocked', "Restocked item\n{{item_name}}\n{{item_options}}\nAvailable quantity: {{available_quantity}}", ['need' => 'item_name']],
        ['estimate', 'Updated estimated completion: {{revised_estimate}}', ['need' => 'revised_estimate']],
        ['after', "What happens next?\nNo action is required. We’ll keep you updated as your order progresses.", ['back' => 'e6f6f3', 'under' => 112, 'radius' => 9]],
        ['p', $help],
    ]),

    /* -------------------------------------------------------------- customer-supplied items */
    'intake_drop_off' => $mail('oi_dropoff', $colors('fd0372', '014935'), 'Your Mecarvi item drop-off is confirmed', 'Item drop-off confirmed', $order, [
        ['p', 'We’ve received the items you dropped off for your order.'],
        ['person', "Customer details\nCustomer name: {{customer_name}}\nEmail: {{customer_email}}\nCustomer number: {{customer_number}}\nPhone: {{intake_phone}}", ['back' => 'f2eee9']],
        ['columns', "Order number: {{order_number}}\nOrder date: {{order_date}}\nDropped off on: {{handed_at}}", ['back' => 'eeedf0', 'line' => 'a9b0c4', 'label' => '000000', 'ink' => '014935', 'radius' => 9]],
        ['handed', "Drop-off location\n{{pickup_location_name}}\n{{pickup_address}}\nDropped off by: {{dropped_off_by}}\nReceived by: {{received_by}}", ['view' => 'boxes']],
        ['intake', "Items received | {{items_received}} total\nItem description | Condition | Defect notes | Received qty", ['rows' => 'intake_items']],
        ['p', 'If any item details are incorrect, please [contact support]({{support_url}}).'],
    ]),
    'intake_pick_up' => $mail('oi_pickup', $colors('fe017e', '014a41'), 'Your Mecarvi item pickup is confirmed', 'Item pickup confirmed', $order, [
        ['p', 'Your customer-supplied items have been picked up.'],
        ['pickedup', "Picked up on: {{handed_at}}\n{{order_number}}\nItems picked up: {{items_count}}"],
        ['person', "Customer details\nCustomer name: {{customer_name}}\nEmail: {{customer_email}}\nCustomer number: {{customer_number}}\nPhone: {{intake_phone}}", ['border' => true, 'between' => 'c5cddd']],
        ['handed', "Pickup location\n{{pickup_location_name}}\n{{pickup_address}}\nPicked up by: {{picked_up_by}}\nReleased by: {{handed_over_by}}", ['view' => 'strip']],
        ['collected', "Collected items\n{{items_picked_up}} picked up", ['rows' => 'intake_items']],
        ['p', 'If any item details are incorrect, please [contact support]({{support_url}}).'],
    ]),

    /* -------------------------------------------------------------- reviews */
    'review_submitted' => $mail('rv_submitted', $colors('f60476', '035046'), 'Your Mecarvi review has been submitted', 'Review submitted', ['Shop now', 'shop_url'], [
        ['p', 'Thank you for sharing your feedback. Your rewards are ready.'],
        ['review', "Your review\n{{product_name}}\n{{item_options}}\n{{rating}} out of 5\nSubmitted on: {{submitted_date}}\n{{review_comment}}"],
        ['rewards', "Your review rewards\nLoyalty points: +{{points_earned}}\nCredited to your account\n{{coupon_value}} OFF\nYour next order\nCoupon code: {{coupon_code}}\nValid until: {{coupon_expiry}}\nSingle use • Apply at checkout", ['need' => 'has_rewards']],
        ['p', 'Rewards are earned for honest reviews, regardless of rating.'],
        ['more', '[View loyalty points]({{loyalty_url}})', ['holds_button' => true]],
    ], ['place' => 'panel', 'footer' => "Need assistance? Contact [support.]({{support_url}})\nMecarvi Embroidery"]),
];
