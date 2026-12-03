<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Local development with `php artisan serve` (2026-11-19): the serve command starts PHP's built-in server
        // with only a few environment variables. Without TEMP / TMP (and USERPROFILE) PHP on Windows falls back to
        // the Windows folder for temporary files, cannot write there, and every file upload (employee photos) fails
        // with "File upload error - unable to create a temporary file" printed before the response — the browser
        // then sees no usable answer. Passing the temp-folder variables through fixes uploads; nothing else changes.
        if ($this->app->runningInConsole()) {
            foreach (['TEMP', 'TMP', 'TMPDIR', 'USERPROFILE'] as $var) {
                if (! in_array($var, ServeCommand::$passthroughVariables, true)) {
                    ServeCommand::$passthroughVariables[] = $var;
                }
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Admin login brute-force protection: 5 attempts per minute per
        // email+IP, and 20 per minute per IP across all emails.
        RateLimiter::for('admin-login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));
            $tooMany = fn () => response()->json(
                ['message' => 'Too many login attempts. Please wait a minute and try again.'],
                429
            );

            return [
                Limit::perMinute(5)->by('admin-login:'.$email.'|'.$request->ip())->response($tooMany),
                Limit::perMinute(20)->by('admin-login-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Partner OTP login: limits per phone number and per IP, so codes cannot be guessed
        // by trying many in a row (a code also expires after 10 minutes).
        $otpTooMany = fn () => response()->json(['message' => 'Too many attempts. Please wait a minute and try again.'], 429);
        RateLimiter::for('partner-send-otp', fn (Request $request) => [
            Limit::perMinute(5)->by('send-otp:'.$request->input('phone'))->response($otpTooMany),
            // Each code is a paid WhatsApp message: cap codes per number per hour as well.
            Limit::perHour(10)->by('send-otp-hour:'.$request->input('phone'))->response($otpTooMany),
            Limit::perMinute(30)->by('send-otp-ip:'.$request->ip())->response($otpTooMany),
        ]);
        RateLimiter::for('partner-verify-otp', fn (Request $request) => [
            Limit::perMinute(10)->by('verify-otp:'.$request->input('phone'))->response($otpTooMany),
            Limit::perMinute(30)->by('verify-otp-ip:'.$request->ip())->response($otpTooMany),
        ]);
        RateLimiter::for('partner-register', fn (Request $request) => Limit::perMinute(10)->by('register-ip:'.$request->ip())->response($otpTooMany));

        // Operations Dashboard TV. Signing in with the display key (key guessing): 10 a minute and 50 an hour per IP.
        // Signed-in TVs (data every minute + a session check every 15 s ≈ 5 a minute each; several TVs may share an IP).
        $tvTooMany = fn () => response()->json(['message' => 'Too many requests. Please wait a minute.'], 429);
        RateLimiter::for('ops-display-signin', fn (Request $request) => [
            Limit::perMinute(10)->by('ops-display-signin:'.$request->ip())->response($tvTooMany),
            Limit::perHour(50)->by('ops-display-signin-hour:'.$request->ip())->response($tvTooMany),
        ]);
        RateLimiter::for('ops-display', fn (Request $request) => Limit::perMinute(120)->by('ops-display:'.$request->ip())->response($tvTooMany));
    }
}
