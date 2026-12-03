<?php

/*
 * Approved WhatsApp messages (COMMUNICATION.docx, received 2026-11-14) — the ONE place their wording lives.
 * Generated from the document: wording, order, line breaks, signatures and placeholders are exactly as approved;
 * the only edit is a restored space between a word and a {placeholder} where Word had dropped it
 * (e.g. "for{project_name}" → "for {project_name}").
 *
 * Used by: OrderManagement (CNS status drafts, statements, reminders), LeadWorkflow (lead customer / partner
 * drafts), ActionHubWhatsapp via config/action_hub.php, and WhatsappMessages::partnerDraft (partner registration).
 * Placeholders are filled from the stored records; a draft is never built while one is missing — the admin is
 * told what to add instead (App\Support\WhatsappMessages::fill). Amounts are written after the ₹ in the text,
 * so amount placeholders are filled without a currency sign (e.g. ₹{amount} → ₹1,18,000).
 * Nothing here is sent automatically: the portal opens a WhatsApp draft and the admin presses Send.
 */
return [
    'partner' => [
        'registration_received' => [
            'label' => 'Registration Request Received',
            'text'  => 'Dear {partner_name},
Thank you for registering as a Referral Partner with Prestige Ventures. We have received your request and will review it shortly.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'registration_approved' => [
            'label' => 'Registration Approved',
            'text'  => 'Dear {partner_name},
Good news! Your Referral Partner registration has been approved. You can now start referring uPVC Windows & Doors opportunities to Prestige Ventures.

We look forward to working with you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'registration_rejected' => [
            'label' => 'Registration Rejected',
            'text'  => 'Dear {partner_name},
Thank you for your interest in becoming a Referral Partner with Prestige Ventures. We are unable to approve your registration at this time.

We appreciate your interest and wish you the best.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
    ],
    'lead' => [
        // Fenestro Leads → customer messages: Fenestro_Lead_Messages.pdf (approved 2026-12-03), wording exactly as in the PDF.
        'enquiry_received' => [
            'label' => 'Enquiry Received',
            'text'  => 'Dear {customer_name},

Thank you for your enquiry for uPVC Windows & Doors.

Our team will contact you shortly to understand your requirement.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_1_not_reachable' => [
            'label' => 'Attempt 1 - Customer Not Reachable',
            'text'  => 'Dear {customer_name},

We tried calling you regarding your uPVC Windows & Doors requirement for your upcoming project but could not reach you.

Please call or WhatsApp us on 8431474741 when convenient.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_1_call_back' => [
            'label' => 'Attempt 1 - Call Back Requested',
            'text'  => 'Dear {customer_name},

As requested, we’ll call you on {date} to discuss your uPVC Windows & Doors requirements.

Thank you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_2_not_reachable' => [
            'label' => 'Attempt 2 - Customer Not Reachable',
            'text'  => 'Dear {customer_name},

We tried calling you again regarding your uPVC Windows & Doors requirement for your upcoming project but could not reach you.

Please call or WhatsApp us on 8431474741 when convenient.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_2_call_back' => [
            'label' => 'Attempt 2 - Call Back Requested',
            'text'  => 'Dear {customer_name},

As requested, we’ll call you on {date} to discuss your uPVC Windows & Doors requirements.

Thank you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_3_not_reachable' => [
            'label' => 'Attempt 3 - Customer Not Reachable',
            'text'  => 'Dear {customer_name},

We tried calling you again regarding your uPVC Windows & Doors requirement for your upcoming project but could not reach you.

Please call or WhatsApp us on 8431474741 when convenient.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_3_call_back' => [
            'label' => 'Attempt 3 - Call Back Requested',
            'text'  => 'Dear {customer_name},

As requested, we’ll call you on {date} to discuss your uPVC Windows & Doors requirements.

Thank you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_scheduled' => [
            'label' => 'Meeting / Measurement Scheduled',
            'text'  => 'Dear {customer_name},

This is to confirm that your meeting is scheduled for the following date and time to discuss your uPVC Windows & Doors requirements and/or take measurements for your upcoming project.

Date: {date}
Time: {time}

We look forward to meeting you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_incomplete' => [
            'label' => 'Measurement Incomplete',
            'text'  => 'Dear {customer_name},

Measurement for {project_name} has been partly completed.

We will contact you shortly to confirm a date and time to complete the remaining measurement.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_rescheduled_internal' => [
            'label' => 'Measurement Rescheduled - Prestige Ventures',
            'text'  => 'Dear {customer_name},

Due to an internal delay, we are unable to start the measurement for {project_name} as planned.

It has been rescheduled to {date} at {time}.

We regret the inconvenience.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_rescheduled_customer' => [
            'label' => 'Measurement Rescheduled - Customer Request',
            'text'  => 'Dear {customer_name},

As requested, measurement for {project_name} has been rescheduled to {date} at {time}.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_completed' => [
            'label' => 'Measurement Completed',
            'text'  => 'Dear {customer_name},

Measurement for {project_name} has been successfully completed.

Our team will now prepare the quotation along with the design specifications and share it with you shortly.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'quotation_shared' => [
            'label' => 'Quotation Shared',
            'text'  => 'Dear {customer_name},

We have shared the quotation for uPVC Windows & Doors for {project_name}.

We look forward to your confirmation and the opportunity to serve you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'closed_internal' => [
            'label' => 'Project Closed - Prestige Ventures',
            'text'  => 'Dear {customer_name},

We regret to inform you that we are unable to proceed with {project_name} due to an internal decision.

Thank you for considering Prestige Ventures.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'closed_customer' => [
            'label' => 'Project Closed - Customer / Unable to Reach',
            'text'  => 'Dear {customer_name},

Since we haven\'t been able to reach you—or as per your request—we have closed your uPVC Windows & Doors enquiry for {project_name} for now.

If you would like to revisit this in the future, please feel free to message or call us anytime, and we will gladly reopen your enquiry!

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'lead_won' => [
            'label' => 'Lead Won',
            'text'  => 'Dear {customer_name},

Thank you for choosing Prestige Ventures! We are pleased to confirm your uPVC Windows & Doors order for {project_name}.

Our team is excited to get started and will keep you updated on the next steps and timelines. Feel free to reach out at 6360474741 anytime if you have any questions!

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
    ],
    'lead_partner' => [
        // Fenestro Leads → partner messages (to the referring partner): Fenestro_Lead_Messages.pdf (approved 2026-12-03).
        'referral_received' => [
            'label' => 'Referral Received',
            'text'  => 'Dear {partner_name},

Thank you for referring {customer_name} to Prestige Ventures.

We have recorded the lead and will keep you informed as it progresses.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_1_not_reachable' => [
            'label' => 'Attempt 1 - Customer Not Reachable',
            'text'  => 'Dear {partner_name},

We tried calling {customer_name} regarding the uPVC Windows & Doors requirement for {project_name} but could not reach the customer.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_1_call_back' => [
            'label' => 'Attempt 1 - Call Back Requested',
            'text'  => 'Dear {partner_name},

We spoke to {customer_name} about the uPVC Windows & Doors requirement for {project_name}. As requested by the customer, we will call back on {date}.

We will keep you informed.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_2_not_reachable' => [
            'label' => 'Attempt 2 - Customer Not Reachable',
            'text'  => 'Dear {partner_name},

We tried calling {customer_name} again regarding the uPVC Windows & Doors requirement for {project_name} but could not reach the customer.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_2_call_back' => [
            'label' => 'Attempt 2 - Call Back Requested',
            'text'  => 'Dear {partner_name},

We spoke to {customer_name} again about the uPVC Windows & Doors requirement for {project_name}. As requested by the customer, we will call back on {date}.

We will keep you informed.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_3_not_reachable' => [
            'label' => 'Attempt 3 - Customer Not Reachable',
            'text'  => 'Dear {partner_name},

We tried calling {customer_name} again regarding the uPVC Windows & Doors requirement for {project_name} but could not reach the customer.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'attempt_3_call_back' => [
            'label' => 'Attempt 3 - Call Back Requested',
            'text'  => 'Dear {partner_name},

We spoke to {customer_name} again about the uPVC Windows & Doors requirement for {project_name}. As requested by the customer, we will call back on {date}.

We will keep you informed.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_scheduled' => [
            'label' => 'Meeting / Measurement Scheduled',
            'text'  => 'Dear {partner_name},

This is to confirm that a meeting is scheduled with {customer_name} for the following date and time to discuss their uPVC Windows & Doors requirements and/or take measurements for their upcoming project.

Date: {date}
Time: {time}

We will keep you informed.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_incomplete' => [
            'label' => 'Measurement Incomplete',
            'text'  => 'Dear {partner_name},

Measurement for {project_name} – {customer_name} has been partly completed.

We will contact the customer shortly to confirm a date and time to complete the remaining measurement.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_rescheduled_internal' => [
            'label' => 'Measurement Rescheduled - Prestige Ventures',
            'text'  => 'Dear {partner_name},

Due to an internal delay, we were unable to start the measurement for {project_name} – {customer_name} as planned.

It has been rescheduled to {date} at {time}.

We regret the inconvenience.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_rescheduled_customer' => [
            'label' => 'Measurement Rescheduled - Customer Request',
            'text'  => 'Dear {partner_name},

As requested by {customer_name}, measurement for {project_name} – {customer_name} has been rescheduled to {date} at {time}.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'measurement_completed' => [
            'label' => 'Measurement Completed',
            'text'  => 'Dear {partner_name},

Measurement for {project_name} – {customer_name} has been successfully completed.

Our team will now prepare the quotation along with the design specifications and share it with the customer shortly.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'quotation_shared' => [
            'label' => 'Quotation Shared',
            'text'  => 'Dear {partner_name},

The quotation for uPVC Windows & Doors for {project_name} – {customer_name}, along with the design specifications, has been shared with the customer.

We look forward to the customer’s confirmation and will keep you informed.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'closed_internal' => [
            'label' => 'Project Closed - Prestige Ventures',
            'text'  => 'Dear {partner_name},

We regret to inform you that we are unable to proceed with {project_name} – {customer_name} due to an internal decision.

Thank you for referring the customer to Prestige Ventures.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'closed_customer' => [
            'label' => 'Project Closed - Customer / Unable to Reach',
            'text'  => 'Dear {partner_name},

The enquiry for {customer_name} ({project_name}) has been closed, either at their request or because we were unable to reach them.

Thank you for the referral. We will gladly reopen the enquiry if they get back in touch with us.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'lead_won' => [
            'label' => 'Lead Won',
            'text'  => 'Dear {partner_name},

Great news! We are pleased to inform you that the {project_name} project for {customer_name} is now confirmed with Prestige Ventures for uPVC Windows & Doors.

Thank you for the referral. We will keep you updated as the project progresses!

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
    ],
    'order' => [
        'quotation_shared' => [
            'label' => 'Quotation Shared',
            'text'  => 'Dear {customer_name},
We have shared the quotation for uPVC Windows & Doors for {project_name}.

We look forward to your confirmation and the opportunity to serve you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'advance_received' => [
            'label' => 'Advance Received',
            'text'  => 'Dear {customer_name},
Thank you. We have received your advance payment of ₹{amount} towards {project_name} towards uPVC Windows & Doors order.

Your payment has been recorded successfully.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
        'part_payment_received' => [
            'label' => 'Part Payment Received',
            'text'  => 'Dear {customer_name},
Thank you. We have received your payment of ₹{amount} for your {project_name} towards uPVC Windows & Doors order.

Your payment has been recorded successfully.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
        'full_payment_received' => [
            'label' => 'Full Payment Received',
            'text'  => 'Dear {customer_name},
Thank you. We have received the full payment for your {project_name} towards uPVC Windows & Doors order.

Your account for this project is now fully paid.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
        'material_arrived' => [
            'label' => 'Material Arrived',
            'text'  => 'Dear {customer_name},
The material required for manufacturing the uPVC Windows & Doors for {project_name} has arrived.

We will now prepare to start production.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'production_started' => [
            'label' => 'Production Started',
            'text'  => 'Dear {customer_name},
Production of your uPVC Windows & Doors for {project_name} has started.

We will keep you informed as we progress towards installation.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        // PRODUCTION COMPLETED (requested 2026-11-18): wording exactly as given, including its own
        // greeting ("Dear Customer,") and sign-off — it differs from the COMMUNICATION.docx layout on purpose.
        'production_completed' => [
            'label' => 'Production Completed',
            'text'  => 'Dear Customer,

We are pleased to inform you that the production of uPVC windows and doors for your {project_name} has been completed.

We will communicate the installation schedule shortly.

Thank you for choosing Prestige Ventures!

Prestige Ventures - Admin',
        ],
        'installation_scheduled' => [
            'label' => 'Installation Scheduled',
            'text'  => 'Dear {customer_name},
Installation of the uPVC Windows & Doors for {project_name} is scheduled for {date}.

Our team will coordinate with you before arrival.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'installation_started' => [
            'label' => 'Installation Started',
            'text'  => 'Dear {customer_name},
Installation of the uPVC Windows & Doors for {project_name} has started today.

We will keep you informed as the work progresses.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'handover_completed' => [
            'label' => 'Installation & Handover Completed',
            'text'  => 'Dear {customer_name},
We are happy to confirm that installation of the uPVC Windows & Doors for {project_name} has been successfully completed and handed over.

Thank you for choosing Prestige Ventures. It has been a pleasure serving you.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'feedback_request' => [
            'label' => 'Feedback Request',
            'text'  => 'Dear {customer_name},
Thank you for choosing Prestige Ventures for the uPVC Windows & Doors for your {project_name}.

We’d love to hear about your experience. Please share your feedback by clicking the link below.

{feedback_link}

Your feedback means a lot to us.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'installation_delayed_internal' => [
            'label' => 'Installation Delayed - Internal',
            'text'  => 'Dear {customer_name},
Due to an internal delay, we are unable to proceed with the installation for {project_name} as planned.

We regret the inconvenience and will inform you of the revised installation date shortly.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'installation_postponed_customer' => [
            'label' => 'Installation Postponed - Customer Request',
            'text'  => 'Dear {customer_name},
As requested, installation for {project_name} has been postponed.

Please let us know your preferred date when you are ready, and we will reschedule the installation.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'installation_rescheduled_customer' => [
            'label' => 'Installation Rescheduled - Customer Request',
            'text'  => 'Dear {customer_name},
As requested, installation for {project_name} has been rescheduled to {date}.

Our team will coordinate with you before arrival.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
    ],
    'receivables' => [
        'statement_balance_due' => [
            'label' => 'Payment Statement - Balance Due',
            'text'  => 'Dear {customer_name},
Please find the payment status for {project_name}:

Project ID: {project_id}
Invoice Amount: ₹{invoice_amount}
Amount Received: ₹{received_amount}
Balance Due: ₹{outstanding_amount}

Please let us know if you have any questions.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
        'statement_fully_paid' => [
            'label' => 'Payment Statement - Fully Paid',
            'text'  => 'Dear {customer_name},
Please find the final payment status for {project_name}:

Project ID: {project_id}
Invoice Amount: ₹{invoice_amount}
Amount Received: ₹{received_amount}
Balance Due: ₹0

Thank you. Your project is now fully paid.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
        'statement_aborted' => [
            'label' => 'Payment Statement - Aborted Project',
            'text'  => 'Dear {customer_name},
Please find the final payment status for the closed project {project_name}:

Total Payments: ₹{payments_amount}
Amount Refunded: ₹{refunded_amount}
Net Amount Retained: ₹{retained_amount}
Balance: ₹{outstanding_amount}

Please contact us if you need any clarification.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
        'payment_reminder' => [
            'label' => 'Payment Reminder',
            'text'  => 'Dear {customer_name},
This is a gentle reminder that ₹{outstanding_amount} is pending towards {project_name}.

Kindly arrange the payment at your earliest convenience. Please ignore this message if payment has already been made.

Thank you.

Regards,
Prestige Ventures - Finance & Accounts
A uPVC Windows & Doors Manufacturing Company',
        ],
    ],
    'action_hub' => [
        'request_received' => [
            'label' => 'Service Request Received',
            'text'  => 'Dear {customer_name},
We have received your {service_type} request.

Ticket No.: {ticket_no}

Our team will contact you shortly and keep you updated.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'scheduled' => [
            'label' => 'Service Scheduled',
            'text'  => 'Dear {customer_name},
Your {service_type} service has been scheduled for:

Date: {date}
Time: {time}

Ticket No.: {ticket_no}

Our service team will visit you as scheduled.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'approaching' => [
            'label' => 'Service Visit Reminder',
            'text'  => 'Dear {customer_name},
A quick reminder that your {service_type} service is scheduled for {date} at {time}.

Ticket No.: {ticket_no}

If you need to change the appointment, please WhatsApp us on 6360474741.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'completed' => [
            'label' => 'Service Completed',
            'text'  => 'Dear {customer_name},
Your {service_type} service has been successfully completed.

Ticket No.: {ticket_no}

Thank you for giving us the opportunity to serve you.

We would appreciate your feedback: {feedback_link}

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'delayed_internal' => [
            'label' => 'Service Delayed - Prestige Ventures',
            'text'  => 'Dear {customer_name},
Due to an internal delay, we are unable to attend your {service_type} request as planned.

We regret the inconvenience. We will share the revised date and time shortly.

Ticket No.: {ticket_no}

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'rescheduled_customer' => [
            'label' => 'Service Rescheduled - Customer Request',
            'text'  => 'Dear {customer_name},
As requested, your {service_type} service has been rescheduled to {date} at {time}.

Ticket No.: {ticket_no}

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'postponed_customer' => [
            'label' => 'Service Postponed - Date Awaited',
            'text'  => 'Dear {customer_name},
As requested, your {service_type} service has been postponed.

Please let us know your preferred date when convenient, and we will reschedule the visit.

Ticket No.: {ticket_no}

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'cancelled_customer' => [
            'label' => 'Service Cancelled - Customer Request',
            'text'  => 'Dear {customer_name},
As requested, your {service_type} service request has been cancelled.

Ticket No.: {ticket_no}

Please feel free to contact us on 6360474741 whenever you need our assistance.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'cancelled_internal' => [
            'label' => 'Service Closed - Prestige Ventures',
            'text'  => 'Dear {customer_name},
Your {service_type} service request has been closed, as communicated to you.

Ticket No.: {ticket_no}

Please contact us on 6360474741 if you need any further assistance.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        // Snag and Service only (requested 2026-11-18): "Service Scheduled" and "Service Rescheduled - Customer
        // Request" with the assigned person's name and saved contact number (Action Hub → Team contacts).
        // Same wording as the two messages above plus the two lines; Scheduled Installation keeps those.
        // {service_name} = the activity in lower case ("service", "snag"), so it never reads "Service service"
        // ("Your service has been scheduled for:", "Your snag has been scheduled for:"; corrected 2026-11-18).
        'scheduled_with_assignee' => [
            'label' => 'Service Scheduled',
            'text'  => 'Dear {customer_name},
Your {service_name} has been scheduled for:

Date: {date}
Time: {time}

Ticket No.: {ticket_no}

Assigned Person: {assigned_person}
Contact Number: {assigned_phone}

Our service team will visit you as scheduled.

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
        'rescheduled_customer_with_assignee' => [
            'label' => 'Service Rescheduled - Customer Request',
            'text'  => 'Dear {customer_name},
As requested, your {service_name} has been rescheduled to {date} at {time}.

Ticket No.: {ticket_no}

Assigned Person: {assigned_person}
Contact Number: {assigned_phone}

Regards,
Prestige Ventures – Admin
A uPVC Windows & Doors Manufacturing Company',
        ],
    ],
];
