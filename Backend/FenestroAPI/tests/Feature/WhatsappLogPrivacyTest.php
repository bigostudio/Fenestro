<?php

namespace Tests\Feature;

use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * No WhatsApp send path writes the full recipient number to the application log — only the masked form
 * (WhatsAppService::mask, e.g. "9198******10"), for accepted, rejected and failed sends alike.
 */
class WhatsappLogPrivacyTest extends TestCase
{
    private const PHONE = '9876543210';        // as entered
    private const FULL = '919876543210';       // as sent to the Cloud API
    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = storage_path('framework/testing/whatsapp-log-privacy-'.getmypid().'.log');
        @unlink($this->logFile);
        // Real log output for this test only, to a throwaway file (TestCase sends logs to the null channel).
        config([
            'logging.default' => 'capture',
            'logging.channels.capture' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug'],
            'logging.channels.stack.channels' => ['capture'],
            'services.whatsapp.enabled' => true, 'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => '123456', 'services.whatsapp.api_version' => 'v21.0',
            'services.whatsapp.otp_template' => 'login_code',
        ]);
        app('log')->forgetChannel('stack');
        app('log')->forgetChannel('capture');
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function log(): string
    {
        return is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
    }

    /** Cloud API answers echo the recipient (contacts.input / wa_id), as the real API does. */
    private function accepted(): array
    {
        return [
            '*/media' => Http::response(['id' => 'media-1']),
            '*/messages' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['input' => self::FULL, 'wa_id' => self::FULL]], 'messages' => [['id' => 'wamid.OK']]]),
        ];
    }

    private function sendAll(WhatsAppService $wa): void
    {
        $wa->sendDocument(self::PHONE, '%PDF-1.4', 'Statement.pdf', 'Your statement');
        $wa->sendDocument(self::PHONE, '%PDF-1.4', 'Statement.pdf', '', 'statement_tpl', ['A']);
        $wa->sendMessage(self::PHONE, 'Hello');
        $wa->sendOtpCode(self::PHONE, '123456');
        $wa->sendTemplate(self::PHONE, 'service_request', []);
        $wa->sendText(self::PHONE, 'Hello');
    }

    private function assertNoFullNumber(int $minEntries): void
    {
        $log = $this->log();
        $this->assertGreaterThanOrEqual($minEntries, substr_count($log, 'WhatsApp'), $log);
        $this->assertStringNotContainsString(self::FULL, $log);
        $this->assertStringNotContainsString(self::PHONE, $log);
        $this->assertStringContainsString(WhatsAppService::mask(self::FULL), $log);
    }

    public function test_accepted_sends_log_only_the_masked_number(): void
    {
        Http::fake($this->accepted());
        $this->sendAll(new WhatsAppService);
        $this->assertNoFullNumber(6);
        $this->assertStringContainsString('WhatsApp document accepted', $this->log());
        // The payload sent to WhatsApp still carries the full number (delivery unchanged).
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && ($r->data()['to'] ?? null) === self::FULL);
    }

    public function test_rejected_sends_log_only_the_masked_number(): void
    {
        $error = Http::response(['error' => ['message' => 'Recipient not allowed', 'code' => 131030]], 400);
        Http::fake(['*/media' => Http::response(['id' => 'media-1']), '*/messages' => $error]);
        $this->sendAll(new WhatsAppService);
        $this->assertNoFullNumber(6);
        $this->assertStringContainsString('WhatsApp document message rejected', $this->log());
    }

    public function test_rejected_pdf_upload_logs_only_the_masked_number(): void
    {
        Http::fake(['*/media' => Http::response(['error' => ['message' => 'Invalid file', 'code' => 100]], 400)]);
        (new WhatsAppService)->sendDocument(self::PHONE, '%PDF-1.4', 'Statement.pdf', 'x');
        $this->assertNoFullNumber(1);
        $this->assertStringContainsString('WhatsApp PDF upload rejected', $this->log());
    }

    public function test_failed_sends_log_only_the_masked_number(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused'));
        $this->sendAll(new WhatsAppService);
        $this->assertNoFullNumber(6);
        $this->assertStringContainsString('WhatsApp document send failed', $this->log());
    }
}
