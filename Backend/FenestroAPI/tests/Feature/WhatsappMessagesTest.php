<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\WhatsappMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The approved WhatsApp messages (config/whatsapp_messages.php, from COMMUNICATION.docx) and the partner drafts. */
class WhatsappMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        'partner' => ['registration_received', 'registration_approved', 'registration_rejected'],
        'lead' => ['enquiry_received', 'attempt_1_not_reachable', 'attempt_1_call_back', 'attempt_2_not_reachable', 'attempt_2_call_back',
            'attempt_3_not_reachable', 'attempt_3_call_back', 'measurement_scheduled', 'measurement_incomplete', 'measurement_rescheduled_internal',
            'measurement_rescheduled_customer', 'measurement_completed', 'quotation_shared', 'closed_internal', 'closed_customer', 'lead_won'],
        'lead_partner' => ['referral_received', 'attempt_1_not_reachable', 'attempt_1_call_back', 'attempt_2_not_reachable', 'attempt_2_call_back',
            'attempt_3_not_reachable', 'attempt_3_call_back', 'measurement_scheduled', 'measurement_incomplete', 'measurement_rescheduled_internal',
            'measurement_rescheduled_customer', 'measurement_completed', 'quotation_shared', 'closed_internal', 'closed_customer', 'lead_won'],
        'order' => ['quotation_shared', 'advance_received', 'part_payment_received', 'full_payment_received', 'material_arrived', 'production_started',
            'production_completed', 'installation_scheduled', 'installation_started', 'handover_completed', 'feedback_request', 'installation_delayed_internal',
            'installation_postponed_customer', 'installation_rescheduled_customer'],
        'receivables' => ['statement_balance_due', 'statement_fully_paid', 'statement_aborted', 'payment_reminder'],
        'action_hub' => ['request_received', 'scheduled', 'approaching', 'completed', 'delayed_internal', 'rescheduled_customer',
            'postponed_customer', 'cancelled_customer', 'cancelled_internal', 'scheduled_with_assignee', 'rescheduled_customer_with_assignee'],
    ];

    /** Requested 2026-11-18 with its own greeting and sign-off ("Dear Customer," … "Prestige Ventures - Admin"): checked exactly. */
    private const OWN_LAYOUT = ['order.production_completed'];

    private const KNOWN = ['customer_name', 'partner_name', 'project_name', 'date', 'time', 'amount', 'project_id', 'invoice_amount', 'received_amount',
        'outstanding_amount', 'payments_amount', 'refunded_amount', 'retained_amount', 'service_type', 'ticket_no', 'feedback_link',
        'assigned_person', 'assigned_phone', 'service_name'];

    public function test_all_64_approved_messages_are_present_greeted_signed_and_well_formed(): void
    {
        $this->assertSame(self::ALL, array_map('array_keys', config('whatsapp_messages')));
        $count = 0;
        foreach (self::ALL as $cat => $keys) {
            foreach ($keys as $key) {
                $text = WhatsappMessages::text($cat, $key);
                $count++;
                if (! in_array("$cat.$key", self::OWN_LAYOUT, true)) {
                    $this->assertMatchesRegularExpression('/^Dear \{(customer_name|partner_name)\},\n/', $text, "$cat.$key");
                    $this->assertMatchesRegularExpression('/\n\nRegards,\nPrestige Ventures (–|-) (Admin|Finance & Accounts)\nA uPVC Windows & Doors Manufacturing Company$/', $text, "$cat.$key");
                    $this->assertSame(1, substr_count($text, 'Regards,'), "$cat.$key");
                }
                // Every placeholder is one the portal fills; no word is glued to a placeholder ("for{project_name}").
                $this->assertSame([], array_diff(WhatsappMessages::placeholders($text), self::KNOWN), "$cat.$key");
                $this->assertDoesNotMatchRegularExpression('/[A-Za-z:]\{/', $text, "$cat.$key");
                $this->assertStringNotContainsString("\n\n\n", $text, "$cat.$key");
            }
        }
        $this->assertSame(64, $count); // incl. 16 customer + 16 partner lead messages of Fenestro_Lead_Messages.pdf (2026-12-03)
        // PRODUCTION COMPLETED: exactly as requested; only the project name is filled in.
        $this->assertSame("Dear Customer,\n\nWe are pleased to inform you that the production of uPVC windows and doors for your {project_name} has been completed.\n\nWe will communicate the installation schedule shortly.\n\nThank you for choosing Prestige Ventures!\n\nPrestige Ventures - Admin",
            WhatsappMessages::text('order', 'production_completed'));
        // The Snag / Service versions are the two approved messages plus exactly the two assigned-person lines, with
        // the activity named once ("Your service / snag has been scheduled", never "Service service"; 2026-11-18).
        foreach (['scheduled' => ['Your {service_type} service has been scheduled for:', 'Your {service_name} has been scheduled for:'],
            'rescheduled_customer' => ['your {service_type} service has been rescheduled to', 'your {service_name} has been rescheduled to']] as $base => [$old, $new]) {
            $plain = WhatsappMessages::text('action_hub', $base);
            $with = WhatsappMessages::text('action_hub', $base.'_with_assignee');
            $this->assertStringContainsString("Ticket No.: {ticket_no}\n\nAssigned Person: {assigned_person}\nContact Number: {assigned_phone}\n\n", $with, $base);
            $this->assertStringNotContainsString('{service_type} service', $with, $base);
            $this->assertSame(str_replace($old, $new, $plain), str_replace("Assigned Person: {assigned_person}\nContact Number: {assigned_phone}\n\n", '', $with), $base);
        }
        // Customer messages never address a partner and the partner messages never address a customer.
        foreach (['partner', 'lead_partner'] as $cat) {
            foreach (self::ALL[$cat] as $key) {
                $this->assertStringStartsWith('Dear {partner_name},', WhatsappMessages::text($cat, $key));
            }
        }
        foreach (['lead', 'order', 'receivables', 'action_hub'] as $cat) {
            foreach (self::ALL[$cat] as $key) {
                // A customer message: by name, or "Dear Customer," in the PRODUCTION COMPLETED wording.
                $this->assertStringStartsWith(in_array("$cat.$key", self::OWN_LAYOUT, true) ? 'Dear Customer,' : 'Dear {customer_name},', WhatsappMessages::text($cat, $key));
            }
        }
    }

    public function test_fill_never_returns_text_with_a_missing_value(): void
    {
        $t = WhatsappMessages::text('order', 'installation_scheduled');
        $this->assertSame(['text' => null, 'missing' => ['date']], WhatsappMessages::fill($t, ['customer_name' => 'A', 'project_name' => 'B', 'date' => '  ']));
        $ok = WhatsappMessages::fill($t, ['customer_name' => 'A', 'project_name' => 'B', 'date' => '01 Dec 2026']);
        $this->assertSame([], $ok['missing']);
        $this->assertStringContainsString('Installation of the uPVC Windows & Doors for B is scheduled for 01 Dec 2026.', $ok['text']);
        $this->assertSame(['1,18,000', '20,000.50', '0'], [WhatsappMessages::money(118000), WhatsappMessages::money(20000.5), WhatsappMessages::money(0)]);
    }

    public function test_partner_registration_drafts_use_the_approved_messages_and_send_nothing(): void
    {
        config(['cns.whatsapp.test_recipient' => null]);
        $admin = User::create(['name' => 'Admin', 'email' => 'a@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
        $p = User::create(['name' => 'Ravi Builders', 'phone' => '9811122233', 'password' => 'x-Correct-9!', 'role' => 'referral_partner', 'is_active' => null]);
        $demo = User::create(['name' => '[DEMO] Demo Partner', 'phone' => '9000020009', 'password' => 'x-Correct-9!', 'role' => 'referral_partner', 'is_active' => null]);
        $token = auth('api')->login($admin);

        // Pending list: "Registration Request Received" for each registration.
        $rows = collect($this->withToken($token)->getJson('/api/admin/partners/pending')->assertOk()->json('data'))->keyBy('id');
        $received = $rows[$p->id]['whatsapp'];
        $this->assertSame(['registration_received', 'Registration Request Received'], [$received['key'], $received['label']]);
        $this->assertStringStartsWith("Dear Ravi Builders,\nThank you for registering as a Referral Partner with Prestige Ventures.", $received['text']);
        $this->assertSame('https://wa.me/919811122233?text='.rawurlencode($received['text']), $received['url']);
        // A [DEMO] partner's fictional number is never used.
        $this->assertSame('https://wa.me/?text=', substr($rows[$demo->id]['whatsapp']['url'], 0, 20));
        $this->assertNull($rows[$demo->id]['whatsapp']['phone']);

        // Approve → "Registration Approved"; reject → "Registration Rejected" (drafts only).
        $ok = $this->withToken($token)->patchJson("/api/admin/partners/{$p->id}/status", ['is_active' => true])->assertOk()->json('whatsapp_draft');
        $this->assertSame('Registration Approved', $ok['label']);
        $this->assertStringStartsWith("Dear Ravi Builders,\nGood news! Your Referral Partner registration has been approved.", $ok['text']);
        $no = $this->withToken($token)->patchJson("/api/admin/partners/{$demo->id}/status", ['is_active' => false])->assertOk()->json('whatsapp_draft');
        $this->assertSame('Registration Rejected', $no['label']);
        $this->assertStringContainsString('We are unable to approve your registration at this time.', $no['text']);
        $this->assertTrue($no['demo']);
        Http::assertNothingSent();
    }
}
