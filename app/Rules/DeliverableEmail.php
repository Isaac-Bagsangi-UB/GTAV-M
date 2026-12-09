<?php

namespace App\Rules;

use App\Support\EmailDomainChecker;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * An email address that can receive mail and is not a disposable (temporary) inbox. This checks deliverability only:
 * ownership is proved separately, by the emailed confirmation link.
 *
 * With an Abstract API key configured, its verdict is used (MX, SMTP mailbox, disposable). Otherwise, or when it
 * cannot answer, the DNS check and the free disposable-domain check are used. When no check can be made (no DNS, the
 * services are down), the address is accepted: an outage is not evidence that an address is wrong.
 * Runs after the format checks ("email"), and only when services.email_check.enabled is on.
 */
class DeliverableEmail implements ValidationRule
{
    public const NO_MAIL_MESSAGE = 'The domain ":domain" cannot receive email. Check the address for typos.';

    public const DISPOSABLE_MESSAGE = 'Temporary or disposable email addresses are not accepted. Use an address you will keep.';

    public const UNDELIVERABLE_MESSAGE = 'This mailbox does not seem to exist. Check the address for typos.';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! config('services.email_check.enabled') || ! is_string($value) || ! str_contains($value, '@')) {
            return;
        }

        $domain = Str::afterLast($value, '@');
        $checker = app(EmailDomainChecker::class);

        if ($verdict = $checker->abstractVerdict($value)) {
            match (true) {
                ! $verdict['mx'] => $fail(str_replace(':domain', $domain, self::NO_MAIL_MESSAGE)),
                $verdict['disposable'] => $fail(self::DISPOSABLE_MESSAGE),
                $verdict['undeliverable'] => $fail(self::UNDELIVERABLE_MESSAGE),
                // A catch-all domain accepts any mailbox name, so deliverability cannot be told: the confirmation
                // link decides.
                default => null,
            };

            return;
        }

        if ($checker->acceptsMail($domain) === false) {
            $fail(str_replace(':domain', $domain, self::NO_MAIL_MESSAGE));

            return;
        }

        if ($checker->isDisposable($domain) === true) {
            $fail(self::DISPOSABLE_MESSAGE);
        }
    }
}
