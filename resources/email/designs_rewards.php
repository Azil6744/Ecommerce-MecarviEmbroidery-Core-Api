<?php

/* The approved designs of the gift card, voucher and loyalty emails. See designs.php. */

$look = fn (string $page, string $pink, string $teal, array $more = []) => $more + [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $teal, 'grey' => 'e8e8e8', 'bold_hi' => true, 'rule' => true, 'bold_link' => true, 'bold_footer' => 'last',
];
$company = 'Mecarvi Embroidery';
$help = "Need assistance? [Contact support]({{support_url}})\nMecarvi Embroidery";
$helpDot = "Need assistance? [Contact support.]({{support_url}})\nMecarvi Embroidery";
$support = ['Contact support', 'support_url'];

/* ------------------------------------------------------------------ gift cards */
$card = [
    1 => ['card' => 'gcard', 'fill' => ['034a47', '01544a'], 'calendar' => 'cal-green'],
    2 => ['card' => 'gcard2', 'fill' => ['054d42', '07776a'], 'calendar' => 'cal-green'],
];
$gift = fn (string $art, array $colors, string $subject, string $heading, array $blocks, ?array $button, array $more = []) => $more + [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'button' => $button, 'place' => 'right', 'blocks' => $blocks,
];
$order = ['View gift card order', 'gift_card_order_url'];
$cardButton = ['View gift card', 'gift_card_url'];
$facts = ['facts' => '135d4b'];

/* ------------------------------------------------------------------ vouchers */
$ticket = fn (string $art, array $more = []) => $more + ['art' => $art, 'calendar' => 'tk-teal'] + ['vt' => ['teal' => '026761', 'back' => 'f2f2f2'], 'vm' => ['teal' => '036156', 'back' => 'f2f2f2'], 'vs' => ['teal' => '03675a', 'back' => 'eff0f2']][$art];
$voucherButton = ['View voucher', 'voucher_url'];
$amount = 'Voucher amount: {{voucher_amount}} {{currency}}';
$full = "{$amount}\nVoucher code: {{voucher_code}}\nExpiration date: {{expiry_date}}";
$left = 'Remaining balance: {{remaining_balance}} {{currency}}';

/* ------------------------------------------------------------------ loyalty points */
$loyal = ['bold_footer' => 'all', 'note_line' => '8d93b5', 'note_bold' => true, 'button_pad' => '11px 14px'];
$rewards = ['View loyalty rewards', 'loyalty_url'];
$orderBox = ['back' => 'e4e6f0', 'title' => '10574a'];

return [
    'gift_card_purchased' => $gift('gc_purchased', $look('ccd6fc', 'fd05a3', '04725f'), 'Your Mecarvi gift card purchase is confirmed', 'Gift card purchase confirmation', [
        ['p', 'Thank you for your purchase. Your digital gift card purchase is confirmed.'],
        ['giftcard', "For {{recipient_name}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8'] + $card[1]],
        ['half', "Purchase details\nOrder number: {{order_number}}\nPurchased on: {{purchased_date}}\nPayment method: {{payment_method}}", $facts],
        ['half', "Delivery details\nRecipient name: {{recipient_name}}\nRecipient email: {{recipient_email}}\nDelivery method: {{delivery_method}}\nDelivery status: {{delivery_status}}", $facts],
        ['total', 'Total paid: {{amount}} {{currency}}', ['back' => 'd5eeed']],
        ['p', 'We’ll notify you when your gift card has been delivered.'],
    ], $order),
    'gift_card_issued' => $gift('gc_issued', $look('cdd3ff', 'fd05a3', '057562'), 'You’ve received a Mecarvi gift card from {{sender_first_name}}!', 'You’ve received a gift card!', [
        ['p', '{{sender_name}} has sent you a {{card_amount}} Mecarvi Embroidery gift card.'],
        ['giftcard', "From {{sender_name}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8'] + $card[1]],
        ['note', "A personal message from {{sender_first_name}}\n{{message}}", ['back' => 'ececec', 'ink' => '000000', 'picture' => 'gc-quote', 'line' => '6e6e87', 'italic' => true, 'need' => 'message', 'title_first' => true]],
        ['redeem', "Your gift card code: {{gift_card_code}}\nEnter this code at checkout to redeem your gift card.", ['holds_button' => true, 'border' => '1e7e64', 'pill' => ['046550', 'd5eae7']]],
    ], ['Shop now', 'shop_url'], ['place' => 'panel']),
    'gift_card_delivered' => $gift('gc_delivered', $look('cdd3ff', 'fd05a3', '057a67'), 'Your Mecarvi gift card has been delivered', 'Gift card delivery confirmation', [
        ['p', 'Your {{card_amount}} Mecarvi Embroidery gift card has been successfully delivered to {{recipient_name}}.'],
        ['giftcard', "For {{recipient_name}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8'] + $card[1]],
        ['half', "Purchase details\nOrder number: {{order_number}}\nPurchased on: {{purchased_date}}\nPayment method: {{payment_method}}\nTransaction ID: {{transaction_id}}", $facts],
        ['half', "Delivery details\nRecipient name: {{recipient_name}}\nRecipient email: {{recipient_email}}\nDelivery method: {{delivery_method}}\nDelivered on: {{delivered_date}}", $facts],
        ['total', 'Delivery status: Delivered', ['back' => 'd4edeb', 'picture' => 'ok-circle', 'label' => '0c5e4e', 'ink' => '06453b', 'keep' => true]],
        ['p', 'Your recipient can now use their gift card at checkout.'],
    ], $order),
    'gift_card_delivery_failed' => $gift('gc_failed', $look('cdd1fd', 'fe06aa', '04876f'), 'Your Mecarvi gift card could not be delivered', 'Gift card delivery failed', [
        ['p', 'We were unable to deliver your {{card_amount}} Mecarvi Embroidery gift card to {{recipient_name}}.'],
        ['giftcard', "For {{recipient_name}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8'] + $card[1]],
        ['facts', "Delivery details\nOrder number: {{order_number}}\nDelivery attempted: {{attempted_date}}\nRecipient name: {{recipient_name}}\nRecipient email: {{recipient_email}}", ['right' => ['recipient_name', 'recipient_email'], 'title' => '1b6752', 'split' => 53]],
        ['total', 'Delivery status: Failed', ['back' => 'fedcdc', 'picture' => 'bad-circle', 'label' => 'a11212', 'ink' => 'bc0103', 'keep' => true]],
        ['note', 'Reason for failed delivery: {{failure_reason}}', ['back' => 'e9e9e9', 'ink' => 'bc0103']],
        ['p', 'Please contact support for assistance with delivering your gift card.'],
    ], $order),
    'gift_card_redeemed' => $gift('gc_redeemed', $look('ccd0fc', 'fe06aa', '058a72'), 'Your Mecarvi gift card redemption is confirmed', 'Gift card redemption confirmation', [
        ['p', 'Your Mecarvi Embroidery gift card has been successfully applied to your order.'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8'] + $card[1]],
        ['facts', "Redemption details\nOrder number: {{order_number}}\nRedeemed on: {{redeemed_date}}", ['right' => ['redeemed_date'], 'title' => '1b6752']],
        ['stats', "Amount redeemed: {{redeemed_amount}} {{currency}}\nRemaining balance: {{remaining_balance}} {{currency}}", ['size' => 25, 'back' => 'e1f3f2', 'line' => '2c6c5b', 'inks' => ['000000', '004939']]],
        ['p', 'Your remaining balance is available for future purchases.'],
    ], $cardButton),
    'gift_card_balance_adjusted' => $gift('gc_adjusted', $look('ced3fd', 'fe06aa', '058a72'), 'Your Mecarvi gift card balance has been adjusted', 'Gift card balance adjustment', [
        ['p', 'An adjustment has been made to your Mecarvi Embroidery gift card balance.'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8'] + $card[1]],
        ['facts', "Adjustment details\nAdjustment ID: {{adjustment_id}}\nAdjusted on: {{adjusted_date}}", ['right' => ['adjusted_date'], 'title' => '1b6752']],
        ['stats', "Previous balance: {{previous_balance}}\nAdjustment amount: {{adjustment_amount}}\nNew balance: {{remaining_balance}}", ['back' => 'e4f4f3', 'line' => '2c6c5b', 'inks' => ['000000', '065141', '065141'], 'corner' => 'currency', 'widths' => [32, 36, 32]]],
        ['note', 'Reason for adjustment: {{reason}}', ['back' => 'ebebeb', 'ink' => '01503a']],
    ], $cardButton),
    'gift_card_expiring' => $gift('gc_expiring', $look('cecffc', 'fe06aa', '058a72'), 'Reminder: Your Mecarvi gift card expires soon', 'Gift card expiration reminder', [
        ['p', 'Your Mecarvi Embroidery gift card will expire soon. You still have a balance available to use.'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8', 'calendar' => 'cal-orange', 'date' => '944e11'] + $card[1]],
        ['stats', "Remaining balance: {{remaining_balance}} {{currency}}\nTime remaining: {{days_left}}", ['size' => 25, 'back' => 'e2f4f3', 'line' => '1c6759', 'inks' => ['054c3a', '934b0f']]],
        ['p', 'Use your remaining gift card balance before the expiration date.'],
    ], ['Shop now', 'shop_url']),
    'gift_card_expired' => $gift('gc_expired', $look('c9cafc', 'fe06aa', '058b74'), 'Your Mecarvi gift card has expired', 'Gift card expired', [
        ['p', 'Your Mecarvi Embroidery gift card has reached its expiration date.'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpired on: {{expiry_date}}", ['back' => 'e8e8e8', 'calendar' => 'cal-red', 'date' => 'bf0c0b'] + $card[1]],
        ['stats', "Balance at expiration: {{expired_balance}} {{currency}}\nGift card status: Expired", ['size' => 25, 'back' => 'fde7e5', 'line' => 'b11d1f', 'inks' => ['000000', 'da0000']]],
        ['p', 'Please contact our support team if you have questions about your expired gift card.'],
    ], $support, ['footer' => $company]),
    'gift_card_suspended' => $gift('gc_suspended', $look('cdc9fd', 'fd06b7', '04917f'), 'Your Mecarvi gift card has been suspended', 'Gift card suspended', [
        ['p', '**Your Mecarvi Embroidery gift card has been temporarily suspended.**'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8', 'date' => '115e54'] + $card[2]],
        ['lines', 'Suspended on: {{suspended_date}}'],
        ['stats', "Remaining balance: {{remaining_balance}} {{currency}}\nGift card status: Suspended", ['size' => 25, 'back' => 'feefd9', 'line' => '873d19', 'inks' => ['000000', '812e00'], 'center' => true]],
        ['note', 'Reason for suspension: {{reason}}', ['back' => 'e7e9eb', 'ink' => '812e00']],
        ['p', 'Your gift card cannot be used while it is suspended.'],
    ], $support, ['footer' => $company]),
    'gift_card_reactivated' => $gift('gc_reactivated', $look('cfc9fd', 'ff06bf', '039588'), 'Your Mecarvi gift card has been reactivated', 'Gift card reactivated', [
        ['p', '**Your Mecarvi Embroidery gift card has been successfully reactivated.**'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpiration date: {{expiry_date}}", ['back' => 'e8e8e8', 'date' => '12665a'] + $card[2]],
        ['lines', 'Reactivated on: {{reactivated_date}}'],
        ['stats', "Remaining balance: {{remaining_balance}} {{currency}}\nGift card status: Active", ['size' => 25, 'back' => 'dcf4ee', 'line' => '135450', 'inks' => ['000000', '05484f'], 'center' => true]],
        ['p', 'You can now use your remaining gift card balance at checkout.'],
    ], $cardButton),
    'gift_card_voided' => $gift('gc_voided', $look('cfc9fd', 'ff06bf', '04978c'), 'Your Mecarvi gift card has been cancelled', 'Gift card cancelled', [
        ['p', '**Your Mecarvi Embroidery gift card has been cancelled and can no longer be used.**'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nExpiration date: {{expiry_date}}", ['back' => 'e5e5e5', 'date' => '0d6d6b'] + $card[2]],
        ['lines', 'Cancelled on: {{cancelled_date}}'],
        ['stats', "Balance at cancellation: {{cancelled_balance}} {{currency}}\nGift card status: Cancelled", ['size' => 25, 'back' => 'fde1e4', 'line' => 'a80b0e', 'inks' => ['000000', 'c90100'], 'center' => true]],
        ['note', 'Reason for cancellation: {{reason}}', ['back' => 'e8e8e8', 'ink' => 'b20804']],
        ['p', 'Please contact our support team if you have questions about this cancellation.'],
    ], $support, ['footer' => $company]),
    'gift_card_refunded' => $gift('gc_refunded', $look('cdc4fd', 'ff06bf', '03998e'), 'Your Mecarvi gift card refund has been issued', 'Gift card refund issued', [
        ['p', '**A refund has been issued for your Mecarvi Embroidery gift card purchase.**'],
        ['giftcard', "Gift card code: {{gift_card_number}}\nFor {{recipient_name}}", ['back' => 'e5e5e5', 'gift' => true] + $card[2]],
        ['facts', "Refund details\nOrder number: {{order_number}}\nRefund issued on: {{refund_date}}\nRefund ID: {{refund_reference}}\nRefund method: {{refund_method}}", ['right' => ['refund_reference', 'refund_method'], 'title' => '005f52', 'split' => 53]],
        ['total', 'Refund amount: {{refund_amount}} {{currency}}', ['back' => 'ceeeec', 'ink' => '023531']],
        ['note', 'Reason for refund: {{reason}}', ['back' => 'e8e8e8', 'ink' => '035048']],
        ['p', 'The refund has been issued to your original payment method.'],
    ], $order, ['footer' => $helpDot]),

    'voucher_issued' => $gift('vc_issued', $look('d0c2fd', 'fd06b5', '029389'), 'Your Mecarvi voucher has been issued', 'Voucher issued', [
        ['p', 'A voucher has been issued to your Mecarvi account and is ready to use.'],
        ['ticket', $full, $ticket('vt')],
        ['p', 'Enter your voucher code at checkout to apply its value to your purchase.'],
    ], $voucherButton, ['footer' => $helpDot]),
    'voucher_redeemed' => $gift('vc_redeemed', $look('d8c6fe', 'fd01b1', '02948a'), 'Your Mecarvi voucher redemption is confirmed', 'Voucher redemption confirmation', [
        ['p', 'Your Mecarvi voucher has been successfully applied to your order.'],
        ['ticket', $full, $ticket('vt')],
        ['facts', "Order number: {{order_number}}\nRedeemed on: {{redeemed_date}}", ['right' => ['redeemed_date'], 'stacked' => true, 'untitled' => true]],
        ['stats', "Amount redeemed: {{redeemed_amount}} {{currency}}\n{$left}", ['size' => 25, 'back' => 'd8f2ee', 'line' => '2f7a6c', 'labels' => '0a4a3e', 'inks' => ['000000', '003f36']]],
        ['p', 'Your remaining voucher balance is available for future purchases.'],
    ], $voucherButton, ['footer' => $helpDot]),
    'voucher_redemption_reversed' => $gift('vc_reversed', $look('ddccfd', 'fe04b6', '03948a'), 'Your Mecarvi voucher redemption has been reversed', 'Voucher redemption reversed', [
        ['p', 'A previous redemption of your Mecarvi voucher has been reversed.'],
        ['ticket', $full, $ticket('vt')],
        ['facts', "Order number: {{order_number}}\nReversed on: {{reversed_date}}", ['right' => ['reversed_date'], 'stacked' => true, 'untitled' => true]],
        ['stats', "Amount reversed: {{restored_amount}} {{currency}}\nUpdated balance: {{remaining_balance}} {{currency}}", ['size' => 25, 'back' => 'd6f0ec', 'line' => '2f7a6c', 'labels' => '053d31', 'inks' => ['000000', '033738']]],
        ['note', 'Reason for reversal: {{reason}}', ['back' => 'e8e8e8', 'ink' => '11443e']],
        ['p', 'Your updated voucher balance is available for future purchases.'],
    ], $voucherButton, ['footer' => $helpDot]),
    'voucher_expiring' => $gift('vc_expiring', $look('dfccfc', 'fd05bb', '039c8d'), 'Reminder: Your Mecarvi voucher expires soon', 'Voucher expiration reminder', [
        ['p', 'Your Mecarvi voucher will expire soon. You still have a balance available to use.'],
        ['ticket', $full, $ticket('vt', ['calendar' => 'tk-orange', 'date' => '7a3f0c'])],
        ['stats', "{$left}\nTime remaining: {{days_left}}", ['back' => 'd4eee9', 'line' => '2f7a6c', 'labels' => ['0a4a3e', '0a4a3e'], 'inks' => ['002c23', '7a3f0c'], 'size' => 25]],
        ['p', 'Use your remaining voucher balance before the expiration date.'],
    ], $voucherButton, ['footer' => $helpDot]),
    'voucher_expired' => $gift('vc_expired', $look('e2cffc', 'ff04bd', '01a393'), 'Your Mecarvi voucher has expired', 'Voucher expired', [
        ['p', 'Your Mecarvi voucher has reached its expiration date and is no longer available to use.'],
        ['ticket', "{$amount}\nVoucher code: {{voucher_code}}\nExpired on: {{expiry_date}}", $ticket('vt', ['calendar' => 'tk-red', 'date' => 'af080c'])],
        ['stats', "Balance at expiration: {{expired_balance}} {{currency}}\nVoucher status: Expired", ['back' => 'ffd5d8', 'line' => 'bb1118', 'inks' => ['000000', 'af060b'], 'size' => 25]],
        ['p', 'Please contact our support team if you have questions about your expired voucher.'],
    ], $support, ['footer' => $company]),
    'voucher_suspended' => $gift('vc_suspended', $look('e4d2fc', 'fe03ba', '02a498'), 'Your Mecarvi voucher has been suspended', 'Voucher suspended', [
        ['p', 'Your Mecarvi voucher has been temporarily suspended.'],
        ['ticket', $full, $ticket('vt', ['date' => '115545'])],
        ['lines', 'Suspended on: {{suspended_date}}'],
        ['stats', "{$left}\nVoucher status: Suspended", ['back' => 'fbf2d5', 'line' => 'cf8623', 'inks' => ['000000', '7b3602'], 'size' => 25]],
        ['note', 'Reason for suspension: {{reason}}', ['back' => 'ebebeb', 'ink' => '743506']],
        ['p', 'Your voucher cannot be used while it is suspended.'],
    ], $support, ['footer' => $company]),
    'voucher_reissued' => $gift('vc_reissued', $look('d3e0fe', 'ff02a7', '057a67'), 'Your Mecarvi voucher has been reissued', 'Voucher reissued', [
        ['p', 'Your Mecarvi voucher has been reissued. Please use the new voucher code below.'],
        ['ticket', "{$amount}\nNew voucher code: {{voucher_code}}\nExpiration date: {{expiry_date}}", $ticket('vm', ['date' => '0d5443'])],
        ['p', 'Your previous voucher code is no longer valid.'],
    ], $voucherButton, ['place' => 'beside']),
    'voucher_extended' => $gift('vc_extended', $look('cfdefe', 'fd05aa', '057562'), 'Your Mecarvi voucher expiration date has been extended', 'Voucher expiration date extended', [
        ['p', 'Good news! Your voucher expiration date has been extended, giving you more time to use your remaining balance.'],
        ['ticket', "{$left}\nVoucher code: {{voucher_code}}", $ticket('vs')],
        ['stats', "Previous expiration date: {{previous_expiry_date}}\nNew expiration date: {{expiry_date}}", ['back' => 'eef2f5', 'line' => '6e717b', 'pictures' => ['tk-dark', 'tk-teal'], 'labels' => ['202224', '06503c'], 'inks' => ['202224', '0b5a46'], 'size' => 19]],
        ['p', 'Your voucher remains valid until the new expiration date.'],
    ], $voucherButton, ['place' => 'beside']),
    'voucher_voided' => $gift('vc_voided', $look('ceddfe', 'ff05ac', '047763'), 'Your Mecarvi voucher has been cancelled', 'Voucher cancelled', [
        ['p', 'Your Mecarvi voucher has been cancelled and is no longer available for use.'],
        ['ticket', "{$amount}\nVoucher code: {{voucher_code}}", $ticket('vs')],
        ['dated', 'Cancelled on: {{cancelled_date}}', ['picture' => 'tk-dark', 'bold_value' => true]],
        ['stats', "{$left}\nVoucher status: Cancelled", ['back' => 'fde6e9', 'line' => '6c6a78', 'pictures' => ['coins-red', 'tick-red'], 'inks' => ['000000', 'b00005']]],
        ['note', 'Reason for cancellation: {{reason}}', ['back' => 'eaeef4', 'ink' => '901110', 'holds_button' => true]],
    ], $support, ['footer' => $company, 'place' => 'panel']),
    'voucher_reactivated' => $gift('vc_reactivated', $look('ceddfc', 'fc0aa7', '047462', ['link' => '000000', 'plain_link' => true, 'bold_footer' => 'all']), 'Your Mecarvi voucher has been reactivated', 'Voucher reactivated', [
        ['p', 'Your Mecarvi voucher has been successfully reactivated and is ready to use.'],
        ['ticket', $full, $ticket('vs', ['date' => '000000', 'date_label' => '08483b'])],
        ['dated', 'Reactivated on: {{reactivated_date}}', ['picture' => 'tk-dark', 'bold' => true]],
        ['stats', "{$left}\nVoucher status: Active", ['back' => 'e1f3f2', 'line' => '4e5b5b', 'pictures' => ['coins-green', 'tick-green'], 'inks' => ['000000', '03473b']]],
    ], $voucherButton),

    'loyalty_account_disabled' => $gift('ly_disabled', $look('cad9fb', 'fd05a8', '06715f', ['bold_footer' => 'last']), 'Your Mecarvi loyalty account has been disabled', 'Loyalty account disabled', [
        ['p', 'Your Mecarvi loyalty account has been disabled. You are currently unable to earn or redeem loyalty points.'],
        ['account', "Points balance: {{points_balance}} points\nLoyalty account status: Disabled\nDisabled on: {{date}}", ['navy' => '1e2938', 'pill' => ['c1000f', 'fddde3'], 'corner' => 'acc-red']],
        ['note', 'Reason for disabling: {{reason}}', ['back' => 'e9e9ea', 'ink' => 'c1000f', 'bar' => 'c1000f']],
        ['p', 'Your points balance is shown for reference and cannot be redeemed while your loyalty account is disabled.'],
    ], $support, ['footer' => $company]),
    'loyalty_account_enabled' => $gift('ly_enabled', $look('c4d2fb', 'ff03a3', '038366', $loyal), 'Your Mecarvi loyalty account has been re-enabled', 'Loyalty account re-enabled', [
        ['p', '**Your Mecarvi loyalty account has been successfully re-enabled. You can now earn and redeem loyalty points again.**'],
        ['account', "Points balance: {{points_balance}} points\nLoyalty account status: Active\nRe-enabled on: {{date}}", ['navy' => '1d2637', 'pill' => ['056248', 'd0fbea'], 'corner' => 'acc-green']],
        ['p', 'If your loyalty account is disabled again due to a violation, it will be **permanently disabled.**'],
    ], $rewards, ['place' => 'beside', 'strong' => '9c0a12']),
    'loyalty_points_earned' => $gift('ly_earned', $look('becffe', 'ff049d', '047765', $loyal), 'You’ve earned Mecarvi loyalty points', 'Loyalty points earned', [
        ['p', 'You’ve earned loyalty points from your recent order. They’ve been added to your loyalty account.'],
        ['points', "Points earned: +{{points_earned}} points\nUpdated points balance: {{points_balance}} points\nEarned on: {{date}}"],
        ['facts', "Order details\nOrder number: {{order_number}}\nOrder date: {{order_date}}\nOrder total: {{order_total}} {{currency}}", ['right' => ['order_total']] + $orderBox],
        ['p', 'Use your points toward eligible future purchases.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_point_redemption' => $gift('ly_redeemed', $look('bccafe', 'fd049a', '077262', $loyal), 'Your Mecarvi loyalty points have been redeemed', 'Loyalty points redeemed', [
        ['p', 'You’ve successfully redeemed loyalty points toward your recent order.'],
        ['points', "Points redeemed: -{{points_redeemed}} points\nRemaining points balance: {{points_balance}} points\nRedeemed on: {{date}}"],
        ['facts', "Order details\nOrder number: {{order_number}}\nOrder date: {{order_date}}\nOrder total: {{order_total}} {{currency}}\nLoyalty discount: {{loyalty_discount}} {{currency}}", ['right' => ['order_total', 'loyalty_discount']] + $orderBox],
        ['p', 'Your remaining points are available for future purchases.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_points_reversed' => $gift('ly_reversed', $look('bfcbfb', 'fe06a0', '026d60', $loyal), 'Your Mecarvi loyalty points have been reversed', 'Loyalty points reversed', [
        ['p', 'The loyalty points redeemed on your cancelled order have been returned to your loyalty account.'],
        ['points', "Points reversed: {{points}} points\nUpdated points balance: {{points_balance}} points\nReversed on: {{date}}"],
        ['facts', "Order details\nOrder number: {{order_number}}\nOrder date: {{order_date}}\nOrder total: {{order_total}} {{currency}}", ['right' => ['order_total']] + $orderBox],
        ['note', 'Reason for reversal: {{reason}}', ['back' => 'e4e6f0', 'ink' => '000000', 'edge' => '026d60', 'edge_width' => 7]],
        ['p', 'The returned points are available to redeem on future eligible purchases.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_points_adjusted' => $gift('ly_adjusted', $look('c1cefc', 'fe07a6', '036b5f', $loyal), 'Your Mecarvi loyalty points have been adjusted', 'Loyalty points adjustment', [
        ['p', 'An adjustment has been made to your loyalty points balance. Please review the updated details below.'],
        ['points', "Previous points balance: {{previous_points_balance}} points\nAdjustment amount: {{points_change}} points\nUpdated points balance: {{points_balance}} points\nAdjusted on: {{date}}"],
        ['note', 'Reason for adjustment: {{reason}}', ['back' => 'e0e3f0', 'ink' => '136953', 'edge' => '036b5f', 'edge_width' => 7]],
        ['p', 'Your updated points balance is available in your loyalty account.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_points_expiring' => $gift('ly_expiring', $look('c0cafb', 'fd059f', '016256', $loyal), 'Your Mecarvi loyalty points are expiring soon', 'Loyalty points expiration reminder', [
        ['p', 'Some of your loyalty points are expiring over the next {{days_left}}. Redeem them before their respective expiration dates.'],
        ['points', "Total points expiring: {{points_expiring}} points\nCurrent points balance: {{points_balance}} points", ['ink' => 'f5b82e', 'medal' => 'pts-clockmark', 'centered' => true]],
        ['grid', "Upcoming expirations\nExpiration date | Points expiring | Time remaining\n{{expiring_points}}", ['back' => 'f5f0ea', 'title' => '0f5a48', 'head_back' => 'f3e3cc', 'rule' => 'cfc3b4', 'picture' => 'pt-brown', 'widths' => [40, 32, 28], 'align' => ['left', 'center', 'center'], 'styles' => [['000000', true], ['000000', true], ['944e0f', true]], 'border' => 'e3dbd0']],
        ['p', 'Redeem your points before their respective expiration dates.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_points_expired' => $gift('ly_expired', $look('bfcbfb', 'fd059f', '055d4f', $loyal), 'Some of your Mecarvi loyalty points have expired', 'Loyalty points expired', [
        ['p', 'Some of your loyalty points have expired and are no longer available for redemption. Your points balance has been updated.'],
        ['points', "Points expired: -{{points_expired}} points\nRemaining points balance: {{points_balance}} points", ['ink' => 'ff5a55', 'medal' => 'pts-clockmark', 'centered' => true]],
        ['dated', 'Expiration date: {{expiry_date}}', ['picture' => 'pt-red', 'back' => 'fdd9dc', 'bold' => true]],
        ['p', 'Your remaining points are available for eligible future purchases.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_tier_upgraded' => $gift('ly_upgraded', $look('c0c9ff', 'ff049d', '04594a', ['note_bold' => false] + $loyal), 'You’ve reached a new Mecarvi loyalty tier', 'Loyalty tier upgraded', [
        ['p', 'Congratulations! You’ve reached {{tier_name}} status in the Mecarvi Loyalty Program and unlocked new benefits.'],
        ['tiers', "Previous tier: {{previous_tier}}\nNew tier: {{tier_name}}", ['up' => true]],
        ['dated', 'Upgraded on: {{date}}', ['picture' => 'pt-green', 'back' => 'ffffff', 'border' => 'aab4c4', 'bold' => true]],
        ['benefits', "Your new {{tier_name}} benefits\n{{tier_benefits}}", ['back' => 'ececef', 'need' => 'tier_benefits']],
        ['p', 'Explore your new tier benefits in your loyalty account.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_tier_downgraded' => $gift('ly_downgraded', $look('c7cafe', 'fd03a9', '035a46', ['note_bold' => false] + $loyal), 'Your Mecarvi loyalty tier has changed', 'Loyalty tier downgraded', [
        ['p', 'Your loyalty tier has changed from {{previous_tier}} to {{tier_name}}. Your benefits have been updated to reflect your new tier.'],
        ['tiers', "Previous tier: {{previous_tier}}\nNew tier: {{tier_name}}"],
        ['dated', 'Downgraded on: {{date}}', ['picture' => 'pt-green', 'back' => 'ffffff', 'border' => 'aab4c4', 'bold' => true]],
        ['benefits', "Your updated {{tier_name}} benefits\n{{tier_benefits}}", ['back' => 'ececef', 'need' => 'tier_benefits']],
        ['note', 'Reason for downgrade: {{reason}}', ['back' => 'ececef', 'ink' => 'ae6812', 'edge' => 'ae6812', 'edge_width' => 7]],
        ['p', 'You can continue earning points to qualify for a higher tier.'],
    ], $rewards, ['place' => 'beside']),
    'loyalty_program_changes' => $gift('ly_program', $look('bcc8fd', 'fd04a5', '015347', ['note_bold' => false] + $loyal), 'Important updates to the Mecarvi Loyalty Program', 'Loyalty program changes', [
        ['p', 'We’re updating the Mecarvi Loyalty Program. Here’s what will change and the benefits available under the updated program.'],
        ['effective', 'Effective date: {{effective_date}}'],
        ['grid', "What’s changing\nProgram feature | Previous | Updated\n{{changes_table}}", ['back' => 'ececef', 'size' => 21, 'rule' => 'c3c6cd', 'line' => 'a5a9b3', 'widths' => [40, 28, 32], 'styles' => [['000000', true], ['5b5e66', false], ['0f6049', true]]]],
        ['benefits', "Your updated benefits\n{{program_benefits}}", ['need' => 'program_benefits', 'size' => 21]],
        ['p', 'Review the updated program terms before the changes take effect.'],
    ], ['View loyalty program', 'loyalty_url'], ['place' => 'beside']),
];
