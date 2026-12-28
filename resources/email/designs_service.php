<?php

/* The approved designs of the support ticket and contract emails. See designs.php. */

$look = fn (string $page, string $pink, string $teal, string $panel, array $more = []) => $more + [
    'page' => $page, 'pink' => $pink, 'teal' => $teal, 'link' => $teal, 'panel' => $panel, 'deep' => $panel, 'grey' => 'eef0f2', 'bold_hi' => true, 'rule' => true, 'bold_link' => true, 'full' => true,
];
$paper = ['bold_footer' => 'last'];
$pen = ['button_icon' => 'ct-pen'] + $paper;
$mail = fn (string $art, array $colors, string $subject, string $heading, array $button, array $blocks, array $more = []) => $more + [
    'art' => $art, 'colors' => $colors, 'subject' => $subject, 'heading' => $heading, 'button' => $button, 'place' => 'right', 'blocks' => $blocks,
];

$ticket = ['View support ticket', 'ticket_url'];
$right = ['hero' => 'right'];
$subject = fn (string $teal, string $back) => ['sheet', "Ticket subject: {{ticket_subject}}\n{{ticket_status}}", ['back' => $back, 'pills' => ['ticket_status' => [$teal, 'ffffff', $teal]], 'rows' => [['line', 'ticket_subject', ['stacked' => true, 'label' => $teal, 'size' => 21, 'right' => 'ticket_status']]]]];
$numbers = fn (string $date, array $more) => ['sheet', "Ticket ID: {{ticket_number}}\n{$date}", $more + ['ink' => 'ffffff', 'pad' => '12px 14px 13px 20px', 'rows' => [['cols', ['ticket_number', 'created_at', 'responded_at'], ['size' => [27, 17], 'ink' => 'ffffff', 'labels' => 'ffffff', 'line' => 'ffffff', 'widths' => [50, 50]]]]]];
$orange = ['b85407', 'fff6ec', 'd06a17'];
$waiting = ['pills' => ['ticket_status' => $orange]];
$deadline = 'If we don’t receive your response by the deadline, this ticket will be automatically closed.';

$view = ['View contract details', 'document_url'];
$amber = fn (string $back) => ['5e4a05', $back, 'd9b146'];
$name = "{{contract_name}}\nContract number: {{contract_number}} | {{contract_version}}";
$title = ['styles' => [['size' => 21, 'bold' => true], ['plain' => true]]];
$dates = ['label_bold' => false, 'size' => 19, 'line' => '9aa0ab', 'valign' => 'top'];

return [
    'ticket_created' => $mail('st_created', $look('f2f4f5', 'fe0471', '02605c', '015f5b'), 'Your Mecarvi support ticket has been created', 'We’ve got your request. | Support ticket created', $ticket, [
        ['p', 'We’ve received your support ticket. Our team will review your request and notify you when a response is available.'],
        $subject('02605c', 'eef0f2'),
        $numbers('Created on: {{created_at}}', ['back' => '015f5b', 'radius' => '10px 10px 0 0', 'bottom' => 0]),
        ['sheet', "Category: {{ticket_category}}\nPriority: {{ticket_priority}}\nCreated by: {{customer_name}}\n{{created_role}}", ['back' => 'edeff1', 'radius' => '0 0 10px 10px', 'top' => 0, 'rows' => [['lists', ['ticket_category', 'ticket_priority', 'customer_name', 'created_role'], ['side' => ['customer_name', 'created_role'], 'split' => 50]]]]],
        ['message', "Your message\n{{ticket_message}}", ['back' => 'edeff1', 'need' => 'ticket_message']],
        ['dated', 'Attachment: {{attachment_name}}', ['picture' => 'st-clip']],
        ['p', 'You can follow your ticket and reply directly from your account.'],
    ], $right),
    'ticket_response' => $mail('st_response', $look('eff1f3', 'fc036e', '016558', '026755'), 'New response to your Mecarvi support ticket', 'You’ve got a new response. | Support ticket update', ['View & reply to ticket', 'ticket_url'], [
        ['p', 'Our support team has responded to your ticket. You can view the response below and reply from your account.'],
        $subject('016558', 'eff1f3'),
        $numbers('Responded on: {{responded_at}}', ['back' => '026755', 'radius' => '10px']),
        ['sheet', "Category: {{ticket_category}}\nPriority: {{ticket_priority}}\nResponded by: {{responder_name}}", ['back' => 'eff1f3', 'rows' => [['lists', ['ticket_category', 'ticket_priority', 'responder_name'], ['side' => ['responder_name'], 'split' => 50]]]]],
        ['message', "{{responder_name}}\n{{responder_role}}\n{{response}}", ['back' => 'eff1f3', 'picture' => 'st-headset', 'need' => 'response']],
        ['dated', 'Attachment: {{attachment_name}}', ['picture' => 'st-clip']],
    ], $right),
    'ticket_resolved' => $mail('st_resolved', $look('f5f4f7', 'ff0268', '025252', '01514f'), 'Your Mecarvi support ticket has been resolved', 'Your support ticket is resolved.', ['View resolved ticket', 'ticket_url'], [
        ['p', 'We’ve resolved your support ticket. Here’s what was done to help.'],
        ['sheet', "Ticket ID: {{ticket_number}}\n{{ticket_status}}\n{{ticket_subject}}\nCategory: {{ticket_category}}\nPriority: {{ticket_priority}}\nResolved on: {{resolved_date}}", ['back' => 'eef0f2', 'edge' => 'fe036a', 'radius' => '0', 'pills' => ['ticket_status' => ['ffffff', '01514f', '01514f']], 'rows' => [
            ['line', 'ticket_number', ['bold' => true, 'ink' => '025252', 'right' => 'ticket_status']], ['line', 'ticket_subject', ['bold' => true, 'size' => 21]], ['hr', 'b9c0c9'],
            ['cols', ['ticket_category', 'ticket_priority', 'resolved_date'], ['size' => 17, 'strong' => false, 'colon' => true, 'valign' => 'top', 'widths' => [38, 26, 36]]],
        ]]],
        ['sheet', "How we resolved your request\n{{resolution}}\nResolved by: {{resolved_by}} · {{resolved_role}}", ['title_above' => '025252', 'back' => 'e3f6f4', 'rows' => [['picture', 'resolution', ['picture' => 'st-check', 'width' => 58]], ['hr', '5f9d98'], ['picture', 'resolved_by', ['picture' => 'st-person', 'width' => 58]]]]],
        ['note', 'Resolution attachment: {{attachment_name}}', ['back' => 'e4f4f1', 'ink' => '000000', 'picture' => 'st-doc', 'width' => 58, 'arrow' => 'st-arrow']],
        ['p', 'If the issue persists, please contact support.'],
    ], $right),
    'ticket_closed' => $mail('st_closed', $look('f1f1f3', 'fc046a', '025959', '015a57'), 'Your Mecarvi support ticket has been closed', 'Your support ticket is closed.', ['View closed ticket', 'ticket_url'], [
        ['p', 'Your support ticket has been closed. You can still view your ticket history for your records.'],
        ['sheet', "{{ticket_number}}\n{{ticket_status}}", ['back' => '015a57', 'ink' => 'ffffff', 'radius' => '10px 10px 0 0', 'pad' => '9px 12px 9px 20px', 'bottom' => 0, 'pills' => ['ticket_status' => ['ffffff', '015a57', 'ffffff']], 'rows' => [['line', 'ticket_number', ['bold' => true, 'size' => 21, 'right' => 'ticket_status']]]]],
        ['sheet', "{{ticket_subject}}\nCreated on: {{created_at}}\nCategory: {{ticket_category}}\nPriority: {{ticket_priority}}\nClosed on: {{closed_date}}\nClosed by: {{closed_by}}", ['border' => 'c0cbd3', 'radius' => '0 0 10px 10px', 'top' => 0, 'rows' => [
            ['line', 'ticket_subject', ['bold' => true, 'size' => 21]], ['hr', 'b9c0c9'],
            ['cols', ['created_at', 'ticket_category', 'ticket_priority'], ['size' => 17, 'strong' => false, 'colon' => true, 'valign' => 'top', 'widths' => [36, 36, 28]]], ['hr', 'b9c0c9'],
            ['cols', ['closed_date', 'closed_by'], ['size' => 17, 'strong' => false, 'colon' => true, 'valign' => 'top', 'widths' => [54, 46]]],
        ]]],
        ['note', 'Reason for closure: {{reason}}', ['back' => 'eceef0', 'ink' => '025959', 'edge' => 'ff026c', 'edge_width' => 13, 'picture' => 'st-folder', 'line' => '025959', 'title_size' => 21]],
        ['p', 'If you still need assistance, view your ticket to check whether it can be reopened, or contact support.'],
    ], $right),
    'ticket_escalated' => $mail('st_escalated', $look('f7f6fb', 'fd016b', '025d4e', '015c4d'), 'Your Mecarvi support ticket has been escalated', 'Your support ticket has been escalated.', $ticket, [
        ['p', 'We’ve escalated your support ticket for further review.'],
        ['escalated', "{{ticket_status}}\nEscalated on: {{escalated_day}}\n{{escalated_time}}\nTicket ID: {{ticket_number}}\n{{ticket_subject}}\nCreated on: {{created_at}}\nCategory: {{ticket_category}}\nPriority: {{ticket_priority}}\nEscalated to: {{escalated_to}}\nEstimated response time: {{estimated_response}}"],
        ['note', 'Reason for escalation: {{reason}}', ['outside' => true, 'ink' => '000000', 'picture' => 'st-quote', 'line' => '025d4e', 'pad' => '2px 10px 8px 4px']],
        ['note', "What happens next\nOur support team will review your request further. We’ll notify you when there is an update.", ['back' => 'e2f5f1', 'picture' => 'st-clipboard', 'line' => '025d4e', 'keep' => true]],
    ], $right),
    'ticket_info_required' => $mail('st_info', $look('eef0f2', 'fe046f', '016e62', '016e62'), 'Additional information needed for your Mecarvi support ticket', 'We need a little more information. | Additional information required', ['Provide information', 'ticket_url'], [
        ['p', 'We need a few additional details to continue reviewing your support ticket.'],
        ['sheet', "Ticket ID: {{ticket_number}}\n{{ticket_status}}\nSubject: {{ticket_subject}}\nCategory: {{ticket_category}}\nPriority: {{ticket_priority}}", $waiting + ['back' => 'f0eff2', 'rows' => [
            ['line', 'ticket_number', ['stacked' => true, 'size' => 21, 'ink' => '016e62', 'label' => '000000', 'right' => 'ticket_status']], ['hr', 'c5cad9'], ['line', 'ticket_subject', ['stacked' => true, 'size' => 19]], ['hr', 'c5cad9'], ['lists', ['ticket_category', 'ticket_priority'], ['side' => ['ticket_priority'], 'split' => 50]],
        ]]],
        ['asks', "Information required\n{{request_intro}}\n{{requested_items}}", ['keep' => false]],
        ['lines', "Requested by {{requested_by}} · {{requested_role}}\n{{requested_date}}"],
        ['lines', "**Response deadline: {{response_deadline}}**\n{$deadline}", ['need' => 'response_deadline']],
        ['p', 'Once we receive your information, our team can continue reviewing your ticket.'],
    ], $right),
    'ticket_response_reminder' => $mail('st_reminder', $look('eff1f3', 'fe046f', '056f64', '056f64'), 'Reminder: Your Mecarvi support ticket is awaiting your response', 'Still waiting for your response. | Support ticket reminder', ['Respond to support ticket', 'ticket_url'], [
        ['p', 'We’re following up on your support ticket. We’re still waiting for the information requested so we can continue assisting you.'],
        ['sheet', "Ticket details\n{{ticket_subject}}\nTicket ID: {{ticket_number}}\nCategory: {{ticket_category}}\nPriority: {{ticket_priority}}\n{{ticket_status}}", $waiting + ['edge' => '056e61', 'edge_width' => 9, 'radius' => '0', 'lines' => 'a9bbcf', 'pad' => '10px 12px 12px 18px', 'rows' => [
            ['line', 'text0', ['bold' => true, 'ink' => '056f64']], ['line', 'ticket_subject', ['bold' => true, 'size' => 21]], ['hr', 'a9bbcf'], ['lists', ['ticket_number', 'ticket_category', 'ticket_priority', 'ticket_status'], ['side' => ['ticket_priority', 'ticket_status'], 'split' => 52]],
        ]]],
        ['sheet', "Response reminder\nInformation requested on {{requested_date}}\nDays awaiting response: {{days_waiting}}\nResponse deadline: {{response_deadline}}\n{{deadline_notice}}", ['back' => 'fdedd2', 'rows' => [
            ['picture', ['text0', 'requested_date'], ['picture' => 'st-clock', 'line' => 'bc5e17', 'styles' => [['bold' => true, 'size' => 19]]]], ['hr', 'bc5e17'], ['cols', ['days_waiting', 'response_deadline'], ['label_bold' => false, 'size' => 19, 'line' => 'bc5e17']], ['line', 'deadline_notice', ['pad' => '8px 0 0']],
        ]]],
        ['asks', "Information still required\n{{requested_items}}", ['back' => 'eef0f2', 'bullets' => true]],
        ['lines', 'Requested by: {{requested_by}} · {{requested_role}}', ['plain' => true]],
        ['p', 'Please reply with the requested details so our team can continue reviewing your ticket.'],
    ], $right),
    'ticket_reopened' => $mail('st_reopened', $look('f3f3f3', 'fe046f', '046154', '026359'), 'Your Mecarvi support ticket has been reopened', 'Your support ticket has been reopened.', $ticket, [
        ['p', 'Your support ticket has been reopened. Our support team will continue reviewing your request.'],
        ['reopened', "Ticket ID: {{ticket_number}}\n{{ticket_subject}}\n{{ticket_status}}\nCreated on: {{created_at}}\nCategory: {{ticket_category}}\nPriority: {{ticket_priority}}", ['back' => 'eceeee']],
        ['sheet', "Reopened on: {{reopened_date}}\nReopened by: {{reopened_by}}", ['rows' => [['cols', ['reopened_date', 'reopened_by'], ['size' => 17, 'strong' => false, 'colon' => true, 'widths' => [50, 50], 'line' => 'b9c4dc']]]]],
        ['note', 'Reason for reopening: {{reason}}', ['outside' => true, 'back' => 'eeedf0', 'top_edge' => 'fa0571', 'picture' => 'st-bubble', 'line' => '046154']],
        ['p', 'You can follow the progress of your request and reply directly through your support ticket.'],
    ], $right),

    'contract_ready' => $mail('ct_ready', $look('eaebef', 'fe0677', '017f70', '015f5b', $pen), 'Your Mecarvi contract is ready for signature', 'Your contract is ready | for signature', ['Review & sign contract', 'document_url'], [
        ['p', 'Your contract is ready for review and electronic signature. Please review the document carefully before signing.'],
        ['paper', "CONTRACT\n{$name}\nIssued on: {{issue_date}}\nSignature deadline: {{signature_deadline}}\nContract effective date: {{start_date}}\nContract expiration date: {{end_date}}\nPrepared for: {{prepared_for}}\n{{contract_status}}", ['back' => 'e2e6e9', 'edge' => '028071', 'fold' => 'ct-fold1', 'pill' => $amber('fbf3cd')]],
        ['p', 'Review the agreement and complete your signature by the date shown above.'],
    ], ['hero' => 'large']),
    'contract_reminder' => $mail('ct_reminder', $look('e7e9ed', 'f8046b', '007766', '014442', $pen), 'Reminder: Your Mecarvi contract is awaiting signature', 'Your signature is due soon', ['Review & sign contract', 'document_url'], [
        ['p', 'Your contract is still awaiting your signature. Please review and sign it by the deadline.'],
        ['deadline', "{{days_label}}: {{days_count}}\nSignature deadline: {{signature_deadline}}\n{{contract_status}}", ['pill' => ['f3cf6a', '014442', 'd9b146']]],
        ['sheet', "{$name}\nIssued on: {{issue_date}}\nPrepared for: {{prepared_for}}\nEffective date: {{start_date}}\nExpiration date: {{end_date}}", ['rows' => [['picture', ['contract_name', 'contract_number'], ['picture' => 'ct-doc'] + $title], ['hr', '9aa0ab'], ['lists', ['issue_date', 'prepared_for', 'start_date', 'end_date'], ['side' => ['start_date', 'end_date'], 'bold_value' => true, 'split' => 50]]]]],
        ['p', 'Complete your signature before the deadline.'],
    ]),
    'contract_revised' => $mail('ct_revised', $look('eaebef', 'fe0471', '02896b', '015f5b', $pen), 'Your revised Mecarvi contract is ready for signature', 'Revised contract ready | for signature', ['Review & sign revised contract', 'document_url'], [
        ['p', 'Your contract has been revised and is ready for review and electronic signature.'],
        ['paper', "REVISED CONTRACT\n{{contract_name}}\nContract number: {{contract_number}}\n{{contract_version}}\nOriginal issue date: {{issue_date}}\nRevised on: {{revised_date}}\nRevised signature deadline: {{signature_deadline}}\nContract effective date: {{start_date}}\nContract expiration date: {{end_date}}\nPrepared for: {{prepared_for}}\n{{contract_status}}", ['back' => 'e2e6e9', 'edge' => '038970', 'fold' => 'ct-fold2', 'pill' => $amber('ffeec8'), 'version' => ['04705a', 'e4f7f3', '3aa58d'], 'mark' => 'fdedc5']],
        ['ruled', "What was updated\n{{updated_fields}}\nReason for revision: {{reason}}", ['line' => 'c3c7d6', 'need' => 'updated_fields']],
        ['p', 'This revised contract supersedes the previous version.'],
    ], ['hero' => 'large']),
    'contract_signed' => $mail('ct_executed', $look('eae9ee', 'fe0471', '015f66', '01575c', $paper), 'Your Mecarvi contract has been fully executed', 'Contract fully executed', ['View signed contract', 'document_url'], [
        ['p', 'All required parties have signed your contract. Your fully executed agreement is now available.'],
        ['sheet', "Fully executed\n{$name}\nOriginal issue date: {{issue_date}}\nFully executed on: {{executed_date}}\nEffective date: {{start_date}}\nContract expiration date: {{end_date}}", ['back' => '01575c', 'ink' => 'ffffff', 'center' => true, 'rows' => [
            ['line', 'text0', ['bold' => true, 'size' => 27, 'small' => 'ct-done', 'underline' => 'fe0471']], ['line', 'contract_name', ['bold' => true, 'size' => 21]], ['line', 'contract_number', ['plain' => true]], ['hr', '9fc3c4'],
            ['cols', ['issue_date', 'executed_date'], ['ink' => 'ffffff', 'labels' => 'ffffff', 'center' => true, 'line' => 'ffffff'] + $dates], ['hr', '9fc3c4'], ['cols', ['start_date', 'end_date'], ['ink' => 'ffffff', 'labels' => 'ffffff', 'center' => true, 'line' => 'ffffff'] + $dates],
        ]]],
        ['signers', "Signatories\n{{signatories}}"],
        ['p', 'You can access your signed agreement for your records.'],
        ['p', '[Download signed PDF]({{pdf_url}})'],
    ], ['link_below' => true]),
    'contract_modification_requested' => $mail('ct_modification', $look('eae9ee', 'fe046f', '026563', '046664', $paper), 'Your Mecarvi contract modification request has been received', 'Contract modification requested', ['View modification request', 'document_url'], [
        ['p', 'We’ve received your request to modify the contract. Our team will review the requested changes and notify you of the next steps.'],
        ['sheet', "CONTRACT DETAILS\n{{contract_name}}\nContract number: {{contract_number}}\nVersion: {{version_number}}\nRequested by: {{requested_by}}\nRequested on: {{requested_date}}\nRequest ID: {{request_number}}", ['edge' => 'fe046d', 'edge_width' => 9, 'radius' => '4px', 'pad' => '2px 4px 4px 16px', 'rows' => [
            ['line', 'text0', ['bold' => true, 'ink' => '026563']], ['line', 'contract_name', ['bold' => true, 'size' => 21]], ['lists', ['contract_number', 'version_number', 'requested_by', 'requested_date', 'request_number'], ['side' => ['requested_date', 'request_number'], 'split' => 52]],
        ]]],
        ['mods', "Requested modifications\n{{modifications}}", ['back' => 'e1e3e5', 'bar' => '017d76']],
        ['state', '{{request_status}} | {{request_note}}', ['picture' => 'ct-pending', 'ink' => 'c4650b']],
    ], ['hero' => 'center']),
    'contract_cancelled' => $mail('ct_cancelled', $look('ebeaef', 'fe0375', '02685e', '015f5b', $paper), 'Your Mecarvi contract has been cancelled', 'Contract cancelled', $view, [
        ['p', 'Your contract has been cancelled and is no longer available for signature.'],
        ['sheet', $name, ['back' => 'e8e8e8', 'rows' => [['picture', ['contract_name', 'contract_number'], ['picture' => 'ct-doc', 'line' => '9aa0ab'] + $title]]]],
        ['sheet', "Original issue date: {{issue_date}}\nCancelled on: {{cancelled_date}}\nContract status: {{contract_status}}", ['rows' => [['cols', ['issue_date', 'cancelled_date', 'contract_status'], ['inks' => ['000000', '000000', 'c4040d'], 'mini' => ['contract_status' => 'ct-x']] + $dates]]]],
        ['note', 'Reason for cancellation: {{reason}}', ['back' => 'fedfe5', 'ink' => 'b3040d', 'edge' => 'c5040e', 'edge_width' => 9]],
        ['p', 'No further signature is required for this contract.'],
    ]),
    'contract_expiring' => $mail('ct_expiring', $look('ebeaf1', 'fe046f', '045f5c', '015f5b', ['deep' => '034a49'] + $paper), 'Reminder: Your Mecarvi contract expires soon', 'Your contract expires soon', $view, [
        ['p', 'Your current agreement is approaching its expiration date. Please review the contract details below.'],
        ['expires', "Contract expiration date: {{end_date}}\n{{days_left}} remaining\nYour contract remains active until expiration.", ['back' => 'f7efe9', 'ink' => 'a8520c']],
        ['sheet', "Contract details\n{$name}\nEffective date: {{start_date}}\nContract status: {{contract_status}}", ['pills' => ['contract_status' => ['045f5c', 'ffffff', '045f5c', 'ct-tick']], 'rows' => [
            ['line', 'text0', ['bold' => true, 'size' => 19, 'ink' => '045f5c']], ['line', 'contract_name', ['bold' => true, 'size' => 21]], ['line', 'contract_number', ['plain' => true]], ['hr', '9aa0ab'], ['cols', ['start_date', 'contract_status'], ['widths' => [38, 62]] + $dates],
        ]]],
        ['p', 'If you need to discuss extending your agreement, please contact support.'],
    ]),
    'contract_expired' => $mail('ct_ended', $look('eceaf6', 'fe046d', '02635b', '015a57', $paper), 'Your Mecarvi contract term has ended', 'Contract term ended', $view, [
        ['p', 'The term of your agreement with Mecarvi Embroidery has ended.'],
        ['sheet', "{{contract_name}}\n{{contract_number}} | {{contract_version}}\nContract status: {{contract_status}}", ['back' => '015a57', 'ink' => 'ffffff', 'split' => 'contract_status', 'pills' => ['contract_status' => ['ffffff', '015a57', 'ffffff', 'ct-term']], 'rows' => [['picture', ['contract_name', 'contract_number'], ['picture' => 'ct-doc-white', 'styles' => [['size' => 21, 'bold' => true], []]]]]]],
        ['sheet', "Contract dates\nOriginal issue date: {{issue_date}}\nEffective date: {{start_date}}\nEnd date: {{end_date}}", ['rows' => [['line', 'text0', ['bold' => true, 'size' => 21, 'ink' => '02635b']], ['cols', ['issue_date', 'start_date', 'end_date'], ['inks' => ['000000', '000000', '02635b'], 'under' => '02635b'] + $dates]]]],
        ['sheet', 'Your agreement is available for your records.', ['back' => 'f3f3f3', 'border' => 'c3c8cf', 'keep' => true, 'rows' => [['picture', 'text0', ['picture' => 'ct-archive', 'line' => '9aa0ab', 'width' => 108]]]]],
        ['p', 'Contact support if you would like to discuss a new agreement.'],
    ]),
    'contract_terminated' => $mail('ct_terminated', $look('ebe9f5', 'fe026c', '035e5b', '015f5b', $paper), 'Your Mecarvi contract has been terminated', 'Your agreement has ended | Terminated', $view, [
        ['p', 'Your agreement with Mecarvi Embroidery has been terminated before its scheduled expiration date.'],
        ['sheet', "{$name}\nTermination effective date: {{terminated_date}}\nContract status: {{contract_status}}\nOriginal issue date: {{issue_date}}\nContract effective date: {{start_date}}\nScheduled expiration: {{end_date}}\nTermination notice date: {{notice_date}}", ['frame' => '015f5b', 'pills' => ['contract_status' => ['bf0202', 'fef7f7', 'bf0202']], 'rows' => [
            ['line', 'contract_name', ['bold' => true, 'size' => 21]], ['line', 'contract_number', ['plain' => true]], ['cols', ['terminated_date', 'contract_status'], ['size' => 32, 'inks' => ['035e5b'], 'widths' => [59, 41], 'pad' => '8px 0 0'] + $dates], ['hr', '9aa0ab'],
            ['cols', ['issue_date', 'start_date'], ['widths' => [50, 50]] + $dates], ['cols', ['end_date', 'notice_date'], ['widths' => [50, 50], 'pad' => '8px 0 0'] + $dates],
        ]]],
        ['note', 'Reason for termination: {{reason}}', ['back' => 'fee9ec', 'ink' => 'bf0202', 'bar' => 'bf0202']],
        ['p', 'Please refer to the agreement for any obligations that remain after termination.'],
    ], ['hero' => 'above', 'second' => 'bf0202']),
];
