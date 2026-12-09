<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Checks the domain of an email address before an account is created for it:
 *
 *  - can it receive mail? Its DNS must list a mail server (MX), or an address record that mail falls back to
 *    (RFC 5321 §5.1). A "null MX" (RFC 7505) says the domain accepts no mail at all.
 *  - is it a disposable (temporary) inbox? A short built-in list answers the common ones at once; others are asked of
 *    the free Kickbox Open API, which receives only the domain, never the address.
 *
 * Answers are cached per domain ("unknown" is not cached, so the next attempt asks again). When DNS or the API cannot
 * be reached, the answer is "unknown" and the address is accepted: an outage must never stop people from signing up.
 */
class EmailDomainChecker
{
    /** Well-known disposable inbox providers, answered without a network call. */
    public const KNOWN_DISPOSABLE = [
        '10minutemail.com', 'dispostable.com', 'getnada.com', 'guerrillamail.com', 'guerrillamailblock.com', 'mailinator.com',
        'maildrop.cc', 'mailnesia.com', 'mintemail.com', 'sharklasers.com', 'temp-mail.org', 'tempmail.com', 'throwawaymail.com',
        'trashmail.com', 'yopmail.com',
    ];

    /** Whether the domain can receive email; null when DNS could not be asked. */
    public function acceptsMail(string $domain): ?bool
    {
        $domain = $this->normalize($domain);

        return Cache::remember('email-domain:mail:'.$domain, now()->addDay(), function () use ($domain): ?bool {
            $mx = $this->dnsRecords($domain, DNS_MX);
            if ($mx === false) {
                return null;
            }
            if ($mx !== []) {
                // A null MX ("." or an empty target) declares that the domain receives no mail.
                return collect($mx)->contains(fn (array $record): bool => trim((string) ($record['target'] ?? ''), '.') !== '');
            }
            $address = $this->dnsRecords($domain, DNS_A | DNS_AAAA);

            return $address === false ? null : $address !== [];
        });
    }

    /** Whether the domain hands out disposable inboxes; null when that cannot be told right now. */
    public function isDisposable(string $domain): ?bool
    {
        $domain = $this->normalize($domain);
        if (in_array($domain, self::KNOWN_DISPOSABLE, true)) {
            return true;
        }

        return Cache::remember('email-domain:disposable:'.$domain, now()->addDays(7), function () use ($domain): ?bool {
            try {
                $response = Http::acceptJson()
                    ->connectTimeout(2)
                    ->timeout((int) config('services.email_check.timeout', 3))
                    ->get(rtrim((string) config('services.email_check.disposable_url'), '/').'/'.rawurlencode($domain));
            } catch (Throwable $e) {
                Log::warning('The disposable email check could not be reached.', ['domain' => $domain, 'error' => $e::class]);

                return null;
            }

            return $response->successful() && is_bool($response->json('disposable')) ? $response->json('disposable') : null;
        });
    }

    /**
     * The optional Abstract Email Validation API (services.email_check.abstract_key, kept server-side): one call that
     * also checks the mailbox over SMTP and spots catch-all domains. It receives the full address, so it runs only when
     * a key is configured. Null when it is not configured or cannot answer (outage, quota, bad key); the caller then
     * falls back to the DNS and disposable checks. Answers are cached for a day under a hash of the address.
     *
     * @return array{mx: bool, disposable: bool, undeliverable: bool, catch_all: bool}|null
     */
    public function abstractVerdict(string $email): ?array
    {
        $key = (string) config('services.email_check.abstract_key');
        if ($key === '') {
            return null;
        }
        $email = mb_strtolower(trim($email));

        return Cache::remember('email-check:abstract:'.hash('sha256', $email), now()->addDay(), function () use ($email, $key): ?array {
            try {
                $response = Http::acceptJson()
                    ->connectTimeout(2)
                    ->timeout((int) config('services.email_check.abstract_timeout', 6))
                    ->get((string) config('services.email_check.abstract_url'), ['api_key' => $key, 'email' => $email]);
            } catch (Throwable $e) {
                Log::warning('The Abstract email check could not be reached.', ['error' => $e::class]);

                return null;
            }

            if (! $response->successful() || ! is_array($response->json('is_mx_found'))) {
                // Never logs the key or the address.
                Log::warning('The Abstract email check gave no answer.', ['status' => $response->status()]);

                return null;
            }

            return [
                'mx' => (bool) $response->json('is_mx_found.value'),
                'disposable' => (bool) $response->json('is_disposable_email.value'),
                // Only a definite "undeliverable": "unknown" (mail servers that refuse SMTP probes) is not a failure.
                'undeliverable' => $response->json('deliverability') === 'UNDELIVERABLE',
                'catch_all' => (bool) $response->json('is_catchall_email.value'),
            ];
        });
    }

    /**
     * The domain's DNS records of the given type: an empty list when it has none, false when the lookup failed.
     *
     * @return list<array<string, mixed>>|false
     */
    public function dnsRecords(string $domain, int $type): array|false
    {
        // The trailing dot stops the resolver from appending a local search domain.
        $records = @dns_get_record($domain.'.', $type);

        return $records === false ? false : array_values($records);
    }

    private function normalize(string $domain): string
    {
        return rtrim(mb_strtolower(trim($domain)), '.');
    }
}
