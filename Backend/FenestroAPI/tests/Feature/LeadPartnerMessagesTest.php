<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ActionHub;
use App\Support\LeadWorkflow;
use App\Support\WhatsappMessages;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Fenestro Leads → WhatsApp messages from Fenestro_Lead_Messages.pdf (approved 2026-12-03): 16 customer and 16 partner
 * messages, each for the same lead status(es). Drafts only — nothing is sent. Fictional people only.
 */
class LeadPartnerMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const SIG = "Regards,\nPrestige Ventures – Admin\nA uPVC Windows & Doors Manufacturing Company";

    private User $admin;

    private User $referrer;

    private User $otherPartner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        ActionHub::forgetHolidays();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00', 'Asia/Kolkata')->utc());
        $this->admin = User::create(['name' => 'COO', 'email' => 'coo@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
        $this->otherPartner = User::create(['name' => 'Other Partner', 'phone' => '9123400099', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->referrer = User::create(['name' => 'Ravi Partner', 'phone' => '9123400021', 'role' => 'referral_partner', 'is_active' => 1]);
    }

    private static function t(string $greet, string ...$paras): string
    {
        return implode("\n\n", ["Dear {{$greet}},", ...$paras, self::SIG]);
    }

    /** The 16 customer messages of the PDF, word for word: key => [label, text]. */
    private static function pdfCustomer(): array
    {
        $cb = ['As requested, we’ll call you on {date} to discuss your uPVC Windows & Doors requirements.', 'Thank you.'];
        $nr1 = ['We tried calling you regarding your uPVC Windows & Doors requirement for your upcoming project but could not reach you.', 'Please call or WhatsApp us on 8431474741 when convenient.'];
        $nr2 = ['We tried calling you again regarding your uPVC Windows & Doors requirement for your upcoming project but could not reach you.', 'Please call or WhatsApp us on 8431474741 when convenient.'];

        return [
            'enquiry_received' => ['Enquiry Received', self::t('customer_name', 'Thank you for your enquiry for uPVC Windows & Doors.', 'Our team will contact you shortly to understand your requirement.')],
            'attempt_1_not_reachable' => ['Attempt 1 - Customer Not Reachable', self::t('customer_name', ...$nr1)],
            'attempt_1_call_back' => ['Attempt 1 - Call Back Requested', self::t('customer_name', ...$cb)],
            'attempt_2_not_reachable' => ['Attempt 2 - Customer Not Reachable', self::t('customer_name', ...$nr2)],
            'attempt_2_call_back' => ['Attempt 2 - Call Back Requested', self::t('customer_name', ...$cb)],
            'attempt_3_not_reachable' => ['Attempt 3 - Customer Not Reachable', self::t('customer_name', ...$nr2)],
            'attempt_3_call_back' => ['Attempt 3 - Call Back Requested', self::t('customer_name', ...$cb)],
            'measurement_scheduled' => ['Meeting / Measurement Scheduled', self::t('customer_name', 'This is to confirm that your meeting is scheduled for the following date and time to discuss your uPVC Windows & Doors requirements and/or take measurements for your upcoming project.', "Date: {date}\nTime: {time}", 'We look forward to meeting you.')],
            'measurement_incomplete' => ['Measurement Incomplete', self::t('customer_name', 'Measurement for {project_name} has been partly completed.', 'We will contact you shortly to confirm a date and time to complete the remaining measurement.')],
            'measurement_rescheduled_internal' => ['Measurement Rescheduled - Prestige Ventures', self::t('customer_name', 'Due to an internal delay, we are unable to start the measurement for {project_name} as planned.', 'It has been rescheduled to {date} at {time}.', 'We regret the inconvenience.')],
            'measurement_rescheduled_customer' => ['Measurement Rescheduled - Customer Request', self::t('customer_name', 'As requested, measurement for {project_name} has been rescheduled to {date} at {time}.')],
            'measurement_completed' => ['Measurement Completed', self::t('customer_name', 'Measurement for {project_name} has been successfully completed.', 'Our team will now prepare the quotation along with the design specifications and share it with you shortly.')],
            'quotation_shared' => ['Quotation Shared', self::t('customer_name', 'We have shared the quotation for uPVC Windows & Doors for {project_name}.', 'We look forward to your confirmation and the opportunity to serve you.')],
            'closed_internal' => ['Project Closed - Prestige Ventures', self::t('customer_name', 'We regret to inform you that we are unable to proceed with {project_name} due to an internal decision.', 'Thank you for considering Prestige Ventures.')],
            'closed_customer' => ['Project Closed - Customer / Unable to Reach', self::t('customer_name', "Since we haven't been able to reach you—or as per your request—we have closed your uPVC Windows & Doors enquiry for {project_name} for now.", 'If you would like to revisit this in the future, please feel free to message or call us anytime, and we will gladly reopen your enquiry!')],
            'lead_won' => ['Lead Won', self::t('customer_name', 'Thank you for choosing Prestige Ventures! We are pleased to confirm your uPVC Windows & Doors order for {project_name}.', 'Our team is excited to get started and will keep you updated on the next steps and timelines. Feel free to reach out at 6360474741 anytime if you have any questions!')],
        ];
    }

    /** The 16 partner messages of the PDF, word for word. */
    private static function pdfPartner(): array
    {
        $cb1 = ['We spoke to {customer_name} about the uPVC Windows & Doors requirement for {project_name}. As requested by the customer, we will call back on {date}.', 'We will keep you informed.'];
        $cb2 = ['We spoke to {customer_name} again about the uPVC Windows & Doors requirement for {project_name}. As requested by the customer, we will call back on {date}.', 'We will keep you informed.'];
        $nr2 = 'We tried calling {customer_name} again regarding the uPVC Windows & Doors requirement for {project_name} but could not reach the customer.';

        return [
            'referral_received' => ['Referral Received', self::t('partner_name', 'Thank you for referring {customer_name} to Prestige Ventures.', 'We have recorded the lead and will keep you informed as it progresses.')],
            'attempt_1_not_reachable' => ['Attempt 1 - Customer Not Reachable', self::t('partner_name', 'We tried calling {customer_name} regarding the uPVC Windows & Doors requirement for {project_name} but could not reach the customer.')],
            'attempt_1_call_back' => ['Attempt 1 - Call Back Requested', self::t('partner_name', ...$cb1)],
            'attempt_2_not_reachable' => ['Attempt 2 - Customer Not Reachable', self::t('partner_name', $nr2)],
            'attempt_2_call_back' => ['Attempt 2 - Call Back Requested', self::t('partner_name', ...$cb2)],
            'attempt_3_not_reachable' => ['Attempt 3 - Customer Not Reachable', self::t('partner_name', $nr2)],
            'attempt_3_call_back' => ['Attempt 3 - Call Back Requested', self::t('partner_name', ...$cb2)],
            'measurement_scheduled' => ['Meeting / Measurement Scheduled', self::t('partner_name', 'This is to confirm that a meeting is scheduled with {customer_name} for the following date and time to discuss their uPVC Windows & Doors requirements and/or take measurements for their upcoming project.', "Date: {date}\nTime: {time}", 'We will keep you informed.')],
            'measurement_incomplete' => ['Measurement Incomplete', self::t('partner_name', 'Measurement for {project_name} – {customer_name} has been partly completed.', 'We will contact the customer shortly to confirm a date and time to complete the remaining measurement.')],
            'measurement_rescheduled_internal' => ['Measurement Rescheduled - Prestige Ventures', self::t('partner_name', 'Due to an internal delay, we were unable to start the measurement for {project_name} – {customer_name} as planned.', 'It has been rescheduled to {date} at {time}.', 'We regret the inconvenience.')],
            'measurement_rescheduled_customer' => ['Measurement Rescheduled - Customer Request', self::t('partner_name', 'As requested by {customer_name}, measurement for {project_name} – {customer_name} has been rescheduled to {date} at {time}.')],
            'measurement_completed' => ['Measurement Completed', self::t('partner_name', 'Measurement for {project_name} – {customer_name} has been successfully completed.', 'Our team will now prepare the quotation along with the design specifications and share it with the customer shortly.')],
            'quotation_shared' => ['Quotation Shared', self::t('partner_name', 'The quotation for uPVC Windows & Doors for {project_name} – {customer_name}, along with the design specifications, has been shared with the customer.', 'We look forward to the customer’s confirmation and will keep you informed.')],
            'closed_internal' => ['Project Closed - Prestige Ventures', self::t('partner_name', 'We regret to inform you that we are unable to proceed with {project_name} – {customer_name} due to an internal decision.', 'Thank you for referring the customer to Prestige Ventures.')],
            'closed_customer' => ['Project Closed - Customer / Unable to Reach', self::t('partner_name', 'The enquiry for {customer_name} ({project_name}) has been closed, either at their request or because we were unable to reach them.', 'Thank you for the referral. We will gladly reopen the enquiry if they get back in touch with us.')],
            'lead_won' => ['Lead Won', self::t('partner_name', 'Great news! We are pleased to inform you that the {project_name} project for {customer_name} is now confirmed with Prestige Ventures for uPVC Windows & Doors.', 'Thank you for the referral. We will keep you updated as the project progresses!')],
        ];
    }

    private function api(string $method, string $url, array $data = [])
    {
        return $this->withToken(auth('api')->login($this->admin))->json($method, '/api/admin/leads'.$url, $data);
    }

    private function newLead(array $extra = []): array
    {
        return $this->api('POST', '', $extra + ['client_name' => 'Meera Nair', 'project_name' => 'Lakeview Villa', 'client_phone' => '9123400031', 'type' => 'B2C', 'referral_partner_id' => $this->referrer->id])
            ->assertCreated()->json('data');
    }

    private function setStatus(array $lead, string $code, array $extra = []): void
    {
        $fresh = $this->api('GET', '/'.$lead['id'])->json('data');
        $this->api('PUT', '/'.$lead['id'], $extra + ['status_code' => $code, 'version' => $fresh['version']])->assertOk();
    }

    public function test_the_catalogue_holds_exactly_the_32_pdf_messages(): void
    {
        foreach (['lead' => self::pdfCustomer(), 'lead_partner' => self::pdfPartner()] as $cat => $pdf) {
            $this->assertSame(array_keys($pdf), array_keys(config("whatsapp_messages.$cat")), "$cat keys");
            foreach ($pdf as $key => [$label, $text]) {
                $this->assertSame($text, WhatsappMessages::text($cat, $key), "$cat.$key text");
                $this->assertSame($label, WhatsappMessages::label($cat, $key), "$cat.$key label");
            }
        }
        // Every message is written by Prestige Ventures Admin to the recipient.
        foreach ([...array_values(self::pdfCustomer()), ...array_values(self::pdfPartner())] as [, $text]) {
            $this->assertStringEndsWith("\n\n".self::SIG, $text);
        }
        // Customer & Orders keeps its own Quotation Shared message (not part of this change).
        $this->assertStringStartsWith("Dear {customer_name},\nWe have shared the quotation", WhatsappMessages::text('order', 'quotation_shared'));
    }

    /** Status → [customer key, partner key, extra fields when setting the status]. */
    public static function statuses(): array
    {
        return [
            'LEAD-RCVD' => ['LEAD-RCVD', 'enquiry_received', 'referral_received', []],
            'ATT-1-NP' => ['ATT-1-NP', 'attempt_1_not_reachable', 'attempt_1_not_reachable', []],
            'ATT-1-CALL-LATER' => ['ATT-1-CALL-LATER', 'attempt_1_call_back', 'attempt_1_call_back', []],
            'ATT-2-NP' => ['ATT-2-NP', 'attempt_2_not_reachable', 'attempt_2_not_reachable', []],
            'ATT-2-CALL-LATER' => ['ATT-2-CALL-LATER', 'attempt_2_call_back', 'attempt_2_call_back', []],
            'ATT-3-NP' => ['ATT-3-NP', 'attempt_3_not_reachable', 'attempt_3_not_reachable', []],
            'ATT-3-CALL-LATER' => ['ATT-3-CALL-LATER', 'attempt_3_call_back', 'attempt_3_call_back', []],
            'MSRMT-SCH' => ['MSRMT-SCH', 'measurement_scheduled', 'measurement_scheduled', ['scheduled_at' => '2026-11-12T10:30']],
            'MSRMT-INC' => ['MSRMT-INC', 'measurement_incomplete', 'measurement_incomplete', ['scheduled_at' => '2026-11-14T11:00']],
            'MSRMT-DLY-RESCLD-ID' => ['MSRMT-DLY-RESCLD-ID', 'measurement_rescheduled_internal', 'measurement_rescheduled_internal', ['scheduled_at' => '2026-11-15T15:00']],
            'MSRMT-DLY-RESCLD-CD' => ['MSRMT-DLY-RESCLD-CD', 'measurement_rescheduled_customer', 'measurement_rescheduled_customer', ['scheduled_at' => '2026-11-16T12:00']],
            'MSRMT-FULL' => ['MSRMT-FULL', 'measurement_completed', 'measurement_completed', ['measured_at' => '2026-11-03T09:30']],
            'QUOTE-SHARED' => ['QUOTE-SHARED', 'quotation_shared', 'quotation_shared', []],
            'MSRMT-ABRT-PV' => ['MSRMT-ABRT-PV', 'closed_internal', 'closed_internal', []],
            'MSRMT-ABRT-CL' => ['MSRMT-ABRT-CL', 'closed_customer', 'closed_customer', []],
            'LEAD-WON' => ['LEAD-WON', 'lead_won', 'lead_won', []],
            'LEAD-LOST' => ['LEAD-LOST', 'closed_customer', 'closed_customer', []],
        ];
    }

    public function test_every_lead_status_has_its_pdf_customer_and_partner_message(): void
    {
        $sorted = function (array $a) { sort($a); return $a; };
        $this->assertSame($sorted(array_keys(LeadWorkflow::statuses())), $sorted(array_keys(self::statuses())));
        foreach (self::statuses() as $code => [, $c, $p]) {
            $this->assertSame(['lead', $c], LeadWorkflow::CUSTOMER_MESSAGES[$code], $code);
            $this->assertSame(['lead_partner', $p], LeadWorkflow::PARTNER_MESSAGES[$code], $code);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statuses')]
    public function test_each_status_prepares_the_pdf_text_for_the_right_customer_and_partner(string $code, string $cKey, string $pKey, array $extra): void
    {
        $lead = $this->newLead();
        if ($code !== 'LEAD-RCVD') {
            $this->setStatus($lead, $code, $extra);
        }
        $callBack = in_array($code, LeadWorkflow::CALL_BACK_STATUSES, true);
        $body = ['to_partner' => true, 'to_customer' => true] + ($callBack ? ['callback_date' => '2026-11-07'] : []);
        $r = $this->api('POST', '/'.$lead['id'].'/whatsapp', $body)->assertOk()->json('recipients');

        $this->assertSame(['customer', 'partner'], array_column($r, 'kind')); // one of each — no duplicates
        [$customer, $partner] = $r;
        $date = $callBack ? '07 Nov 2026' : (isset($extra['scheduled_at']) ? CarbonImmutable::parse($extra['scheduled_at'])->format('d M Y') : null);
        $time = isset($extra['scheduled_at']) ? CarbonImmutable::parse($extra['scheduled_at'])->format('h:i A') : null;
        $fill = fn (string $t) => strtr($t, array_filter(['{customer_name}' => 'Meera Nair', '{partner_name}' => 'Ravi Partner', '{project_name}' => 'Lakeview Villa', '{date}' => $date, '{time}' => $time]));

        $this->assertSame($fill(self::pdfCustomer()[$cKey][1]), $customer['text']);
        $this->assertSame(self::pdfCustomer()[$cKey][0], $customer['label']);
        $this->assertSame('919123400031', $customer['wa_number']);
        $this->assertSame($fill(self::pdfPartner()[$pKey][1]), $partner['text']);
        $this->assertSame(self::pdfPartner()[$pKey][0], $partner['label']);
        $this->assertSame(['Ravi Partner', '919123400021'], [$partner['name'], $partner['wa_number']]); // the referring partner only
        $this->assertStringNotContainsString('{', $customer['text'].$partner['text']);
        Http::assertNothingSent();
    }

    public function test_call_back_drafts_need_the_call_back_date_and_never_use_a_measurement_date(): void
    {
        $lead = $this->newLead();
        $this->setStatus($lead, 'MSRMT-SCH', ['scheduled_at' => '2026-11-12T10:30']);
        $this->setStatus($lead, 'ATT-2-CALL-LATER');
        $this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => true, 'to_customer' => true])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'call-back date'));
        $this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => false, 'to_customer' => true, 'callback_date' => '07-11-2026'])
            ->assertStatus(422)->assertJsonValidationErrors('callback_date');
        $text = $this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => false, 'to_customer' => true, 'callback_date' => '2026-11-20'])->assertOk()->json('recipients.0.text');
        $this->assertStringContainsString('we’ll call you on 20 Nov 2026 to discuss', $text);
        $this->assertStringNotContainsString('12 Nov 2026', $text);
    }

    public function test_no_partner_draft_without_a_referring_partner_and_customer_drafts_still_work(): void
    {
        $lead = $this->newLead(['referral_partner_id' => null]);
        $this->setStatus($lead, 'MSRMT-FULL', ['measured_at' => '2026-11-03T09:30']);
        $this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => true, 'to_customer' => true])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no referring partner'));
        $this->assertSame(['customer'], array_column($this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => false, 'to_customer' => true])->assertOk()->json('recipients'), 'kind'));
    }

    public function test_a_missing_project_name_is_reported_instead_of_preparing_a_draft(): void
    {
        $lead = $this->newLead(['project_name' => null]);
        $this->setStatus($lead, 'MSRMT-FULL', ['measured_at' => '2026-11-03T09:30']);
        $this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => true, 'to_customer' => false])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Measurement Completed') && str_contains($m, 'project name'));
    }

    public function test_each_request_logs_one_draft_entry_without_numbers_or_text(): void
    {
        $lead = $this->newLead();
        $this->setStatus($lead, 'LEAD-WON');
        $this->api('POST', '/'.$lead['id'].'/whatsapp', ['to_partner' => true, 'to_customer' => true])->assertOk();
        $logged = collect($this->api('GET', '/'.$lead['id'].'/history')->json('data'))->where('event', 'whatsapp_draft')->values();
        $this->assertCount(1, $logged);
        $this->assertSame(['customer', 'partner'], $logged[0]['details']['recipients']);
        $this->assertStringNotContainsString('9123400', json_encode($logged->all()));
        $this->assertStringNotContainsString('Dear', json_encode($logged->all()));
    }
}
