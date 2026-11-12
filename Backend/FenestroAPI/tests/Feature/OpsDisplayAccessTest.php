<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Settings → TV Display Access: admin-chosen display key (save / update / show / revoke). */
class OpsDisplayAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ops-display:127.0.0.1', 'ops-display-signin:127.0.0.1', 'ops-display-signin-hour:127.0.0.1'] as $k) {
            RateLimiter::clear($k);
        }
        $this->admin = User::create(['name' => 'Admin Person', 'email' => 'admin@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    private function as(?User $u, string $method, string $path = '', array $body = [])
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $req = $u ? $this->withToken(JWTAuth::fromUser($u)) : $this->withHeaders(['Authorization' => '']);

        return $req->json($method, '/api/admin/ops-display-access'.$path, $body);
    }

    private function save(string $key)
    {
        return $this->as($this->admin, 'PUT', '', ['key' => $key]);
    }

    /** As a TV: sign in with the key, then read the data with the session (a refused sign-in is returned as is). */
    private function tv(string $key)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $r = $this->withHeaders(['Authorization' => ''])->postJson('/api/display/session', ['key' => $key]);
        if ($r->status() !== 201) {
            return $r;
        }

        return $this->withHeaders(['Authorization' => '', 'X-Display-Session' => $r->json('session')])->getJson('/api/display/operations');
    }

    public function test_only_administrators_can_see_set_show_or_revoke_the_key(): void
    {
        $this->save('Factory-TV-2026')->assertOk();
        $partner = User::create(['name' => 'Partner', 'phone' => '9000000002', 'role' => 'referral_partner', 'is_active' => 1]);
        foreach ([['GET', ''], ['PUT', ''], ['GET', '/key'], ['DELETE', '']] as [$m, $p]) {
            $this->as(null, $m, $p, ['key' => 'Hacker-Key-0001'])->assertUnauthorized();
            $this->assertContains($this->as($partner, $m, $p, ['key' => 'Hacker-Key-0001'])->status(), [401, 403]);
        }
        $this->tv('Factory-TV-2026')->assertOk(); // unchanged by the refused attempts
        $this->tv('Hacker-Key-0001')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->withHeaders(['Authorization' => '', 'X-Display-Key' => 'Factory-TV-2026'])->getJson('/api/admin/ops-display-access/key')->assertUnauthorized(); // TV key cannot manage
    }

    public function test_save_stores_the_key_encrypted_and_hashed_never_in_clear_status_or_logs(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) { $logged[] = $e->message.' '.json_encode($e->context); });
        $key = 'My-Factory-TV-Key-91';

        $r = $this->save($key)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString($key, $r->getContent());
        $this->assertTrue($r->json('status.active'));
        $this->assertTrue($r->json('status.current.can_show'));

        $row = DB::table('ops_display_keys')->whereNull('revoked_at')->first();
        $this->assertStringNotContainsString($key, json_encode($row));        // not in clear anywhere in the row
        $this->assertNotEmpty($row->key_encrypted);
        $status = $this->as($this->admin, 'GET')->assertOk()->getContent();
        $this->assertStringNotContainsString($key, $status);
        foreach (['key_hash', 'key_salt', 'key_encrypted'] as $f) {
            $this->assertStringNotContainsString($f, $status);
        }
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString($key, implode("\n", $logged));

        $this->tv($key)->assertOk();
    }

    public function test_show_returns_the_current_key_only_on_explicit_admin_request(): void
    {
        $this->as($this->admin, 'GET', '/key')->assertNotFound();
        $this->save('Shown-Key-12345')->assertOk();
        $this->as($this->admin, 'GET', '/key')->assertOk()->assertExactJson(['key' => 'Shown-Key-12345'])->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_updating_the_key_replaces_the_previous_one_immediately(): void
    {
        $this->save('First-Key-0001')->assertOk();
        $this->tv('First-Key-0001')->assertOk();
        $this->save('Second-Key-0002')->assertOk()->assertJsonPath('message', 'Display key updated. The previous key no longer works — TVs must use the new key.');
        $this->tv('First-Key-0001')->assertUnauthorized();
        $this->tv('Second-Key-0002')->assertOk();
        $this->as($this->admin, 'GET', '/key')->assertExactJson(['key' => 'Second-Key-0002']);
        $this->assertSame(1, DB::table('ops_display_keys')->whereNull('revoked_at')->count());
        $this->assertSame('replaced', DB::table('ops_display_keys')->where('revoked_at', '!=', null)->value('revoked_reason'));
    }

    public function test_weak_or_unsendable_keys_are_refused(): void
    {
        foreach (['short', '', 'has a space1', 'accént-key-1', str_repeat('x', 129)] as $bad) {
            $this->save($bad)->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('ops_display_keys')->count());
        $this->save('8chars!!')->assertOk();
    }

    public function test_revoke_disconnects_every_tv_until_a_new_key_is_saved(): void
    {
        $this->save('Revoke-Me-2026')->assertOk();
        $r = $this->as($this->admin, 'DELETE')->assertOk()->assertJson(['revoked' => true, 'status' => ['active' => false]]);
        $this->assertSame(['revoked_by_admin', 'Admin Person'], [$r->json('status.last_revoked.reason'), $r->json('status.last_revoked.revoked_by')]);
        $this->tv('Revoke-Me-2026')->assertUnauthorized();
        $this->as($this->admin, 'GET', '/key')->assertNotFound();
        $this->as($this->admin, 'DELETE')->assertOk()->assertJson(['revoked' => false]);
        $this->save('Revoke-Me-2026')->assertOk(); // the same key may be set again
        $this->tv('Revoke-Me-2026')->assertOk();
    }

    public function test_a_hash_only_key_from_before_keeps_working_but_cannot_be_shown(): void
    {
        $salt = bin2hex(random_bytes(16));
        DB::table('ops_display_keys')->insert(['key_salt' => $salt, 'key_hash' => \App\Support\OpsDisplayAccess::hash($salt, 'Legacy-Key-0000'), 'created_by' => 'Carried over from .env', 'created_at' => now(), 'updated_at' => now()]);
        $this->tv('Legacy-Key-0000')->assertOk();
        $this->assertFalse($this->as($this->admin, 'GET')->json('current.can_show'));
        $this->as($this->admin, 'GET', '/key')->assertNotFound();
    }
}
