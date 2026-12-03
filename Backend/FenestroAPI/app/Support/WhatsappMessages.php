<?php

namespace App\Support;

use App\Models\User;

/**
 * The approved WhatsApp messages (config/whatsapp_messages.php, from COMMUNICATION.docx) and the one
 * placeholder filler every draft uses. A draft is NEVER built while a placeholder has no value: the
 * caller gets the list of what is missing and tells the admin what to add instead.
 *
 * Nothing is sent from here — every workflow opens a WhatsApp draft (wa.me click-to-chat) that the
 * admin reviews and sends in WhatsApp.
 */
final class WhatsappMessages
{
    /** The approved text of a message, e.g. text('order', 'quotation_shared'). */
    public static function text(string $category, string $key): string
    {
        $text = config("whatsapp_messages.$category.$key.text");
        if (! is_string($text) || $text === '') {
            throw new \InvalidArgumentException("Unknown WhatsApp message $category.$key");
        }

        return $text;
    }

    public static function label(string $category, string $key): string
    {
        return (string) config("whatsapp_messages.$category.$key.label", $key);
    }

    /** Placeholder names used in a text, in order of first use ("{customer_name}" → "customer_name"). */
    public static function placeholders(string $text): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Fill $text from $values (name => value). Any placeholder whose value is missing, null or blank
     * is reported in 'missing' and NO text is returned.
     *
     * @return array{text: ?string, missing: string[]}
     */
    public static function fill(string $text, array $values): array
    {
        $vars = [];
        $missing = [];
        foreach (self::placeholders($text) as $name) {
            $v = $values[$name] ?? null;
            if ($v === null || trim((string) $v) === '') {
                $missing[] = $name;
            } else {
                $vars['{'.$name.'}'] = (string) $v;
            }
        }

        return $missing ? ['text' => null, 'missing' => $missing] : ['text' => strtr($text, $vars), 'missing' => []];
    }

    /**
     * An amount as written after the ₹ in the approved texts ("₹{amount}"): Indian grouping, paise
     * only when present — 118000 → "1,18,000", 20000.5 → "20,000.50".
     */
    public static function money(float $amount): string
    {
        return ltrim(OrderManagement::rupees($amount), '-₹');
    }

    /**
     * Partner registration draft (Partners page): $key = registration_received / registration_approved /
     * registration_rejected. Addressed like every other draft: the test number when configured; no
     * recipient for a [DEMO] partner (fictional number); otherwise the partner's own valid mobile.
     *
     * @return array{key: string, label: string, name: string, text: ?string, url: ?string, phone: ?string,
     *               test_recipient: bool, demo: bool, missing: string[], reason: ?string}
     */
    public static function partnerDraft(User $partner, string $key): array
    {
        $name = trim((string) $partner->name);
        $filled = self::fill(self::text('partner', $key), ['partner_name' => $name]);
        $demo = str_starts_with($name, '[DEMO]');
        $draft = ['key' => $key, 'label' => self::label('partner', $key), 'name' => $name, 'text' => $filled['text'], 'url' => null, 'phone' => null,
            'test_recipient' => false, 'demo' => $demo, 'missing' => $filled['missing'], 'reason' => null];
        if ($filled['text'] === null) {
            $draft['reason'] = 'The partner name is missing, so the WhatsApp message could not be prepared.';

            return $draft;
        }
        $test = OrderManagement::normalisePhone((string) config('cns.whatsapp.test_recipient'));
        if ($test) {
            $draft['phone'] = $test;
            $draft['test_recipient'] = true;
        } elseif ($demo) {
            $draft['url'] = 'https://wa.me/?text='.rawurlencode($filled['text']);
            $draft['reason'] = 'Demo partner: no number is used. Choose a chat in WhatsApp to test this message.';

            return $draft;
        } else {
            $draft['phone'] = OrderManagement::normalisePhone((string) $partner->phone);
        }
        if (! $draft['phone']) {
            $draft['reason'] = 'This partner has no valid 10-digit mobile number, so WhatsApp could not be opened.';

            return $draft;
        }
        $draft['url'] = 'https://wa.me/'.$draft['phone'].'?text='.rawurlencode($filled['text']);

        return $draft;
    }
}
