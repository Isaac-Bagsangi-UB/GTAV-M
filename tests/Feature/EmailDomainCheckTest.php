<?php

namespace Tests\Feature;

use App\Models\AccountInvitation;
use App\Models\User;
use App\Support\EmailDomainChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class EmailDomainCheckTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://open.kickbox.com/v1/disposable/*';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.email_check.enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * DNS answers per domain: a list of MX targets, [] for "no MX" (then the A record decides), or false for a failed lookup.
     *
     * @param  array<string, list<string>|false>  $mx
     * @param  list<string>  $withAddress  domains that have an A record
     */
    private function fakeDns(array $mx, array $withAddress = []): void
    {
        $this->partialMock(EmailDomainChecker::class, function (MockInterface $mock) use ($mx, $withAddress): void {
            $mock->shouldReceive('dnsRecords')->andReturnUsing(function (string $domain, int $type) use ($mx, $withAddress) {
                if ($type === DNS_MX) {
                    $targets = $mx[$domain] ?? [];

                    return $targets === false ? false : array_map(fn (string $target): array => ['target' => $target], $targets);
                }

                return in_array($domain, $withAddress, true) ? [['ip' => '203.0.113.10']] : [];
            });
        });
    }

    private function register(string $email): TestResponse
    {
        return $this->post('/register', [
            'role' => User::ROLE_ATTENDEE, 'first_name' => 'Elena', 'last_name' => 'Marquez', 'email' => $email,
            'company' => 'Harbor Freight Co', 'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!', 'terms' => '1',
        ]);
    }

    public function test_an_address_whose_domain_cannot_receive_mail_is_refused(): void
    {
        $this->fakeDns(['gmial.com' => [], 'nomail.example' => ['.']]);

        $this->register('elena@gmial.com')->assertSessionHasErrors(['email' => 'The domain "gmial.com" cannot receive email. Check the address for typos.']);
        $this->register('elena@nomail.example')->assertSessionHasErrors('email');

        $this->assertSame(0, User::count());
    }

    public function test_a_domain_without_mx_but_with_an_address_record_is_accepted(): void
    {
        $this->fakeDns(['small-company.example' => []], ['small-company.example']);
        Http::fake([self::API => Http::response(['disposable' => false])]);

        $this->register('elena@small-company.example')->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue(User::where('email', 'elena@small-company.example')->exists());
    }

    public function test_a_disposable_inbox_is_refused_and_only_the_domain_is_sent_to_the_api(): void
    {
        $this->fakeDns(['burner.example' => ['mx.burner.example']]);
        Http::fake([self::API => Http::response(['disposable' => true])]);

        $this->register('elena.private@burner.example')
            ->assertSessionHasErrors(['email' => 'Temporary or disposable email addresses are not accepted. Use an address you will keep.']);

        $this->assertSame(0, User::count());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://open.kickbox.com/v1/disposable/burner.example');
        Http::assertNotSent(fn (Request $request): bool => str_contains(urldecode($request->url()), 'elena.private'));
    }

    public function test_well_known_disposable_domains_are_refused_without_asking_the_api(): void
    {
        $this->fakeDns(['mailinator.com' => ['mail.mailinator.com']]);
        Http::fake();

        $this->register('someone@Mailinator.com')->assertSessionHasErrors('email');

        Http::assertNothingSent();
    }

    public function test_answers_are_cached_per_domain(): void
    {
        $this->fakeDns(['harbor.example' => ['mx.harbor.example']]);
        Http::fake([self::API => Http::response(['disposable' => false])]);

        $this->register('first@harbor.example')->assertSessionHasNoErrors();
        auth()->logout();
        $this->register('second@harbor.example')->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        $this->assertSame(2, User::count());
    }

    public function test_sign_up_still_works_when_the_api_or_dns_is_unavailable(): void
    {
        $this->fakeDns(['harbor.example' => ['mx.harbor.example'], 'offline-dns.example' => false]);
        Http::fake([self::API => Http::response('Service unavailable', 503)]);

        $this->register('first@harbor.example')->assertSessionHasNoErrors()->assertRedirect();
        auth()->logout();
        $this->register('second@offline-dns.example')->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(2, User::count());
        // "Unknown" is not remembered: the next sign-up asks again.
        Http::assertSentCount(2);
    }

    public function test_invitations_get_the_same_check(): void
    {
        Notification::fake();
        $this->fakeDns(['burner.example' => ['mx.burner.example']]);
        Http::fake([self::API => Http::response(['disposable' => true])]);

        $this->actingAs(User::factory()->admin()->create())->post(route('admin.invitations.store'), [
            'first_name' => 'Lito', 'last_name' => 'Ramos', 'email' => 'lito@burner.example', 'role' => User::ROLE_SPEAKER,
        ])->assertSessionHasErrors('email');

        $this->assertSame(0, AccountInvitation::count());
        Notification::assertNothingSent();
    }

    /**
     * One Abstract Email Validation answer.
     *
     * @return array<string, mixed>
     */
    private function abstractAnswer(string $deliverability, bool $mx = true, bool $disposable = false, bool $catchAll = false): array
    {
        return [
            'deliverability' => $deliverability,
            'is_mx_found' => ['value' => $mx, 'text' => $mx ? 'TRUE' : 'FALSE'],
            'is_disposable_email' => ['value' => $disposable, 'text' => $disposable ? 'TRUE' : 'FALSE'],
            'is_catchall_email' => ['value' => $catchAll, 'text' => $catchAll ? 'TRUE' : 'FALSE'],
        ];
    }

    public function test_with_an_abstract_key_a_mailbox_that_does_not_exist_is_refused_and_catch_all_domains_are_accepted(): void
    {
        config(['services.email_check.abstract_key' => 'test-key']);
        Http::fake([
            'emailvalidation.abstractapi.com/*nobody*' => Http::response($this->abstractAnswer('UNDELIVERABLE')),
            'emailvalidation.abstractapi.com/*anyone*' => Http::response($this->abstractAnswer('UNKNOWN', catchAll: true)),
        ]);

        $this->register('nobody@harbor.example')->assertSessionHasErrors(['email' => 'This mailbox does not seem to exist. Check the address for typos.']);
        $this->register('anyone@catchall.example')->assertSessionHasNoErrors();

        $this->assertSame(['anyone@catchall.example'], User::pluck('email')->all());
        // The key stays on the server: it goes only to Abstract, as a query parameter of a server-side request.
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://emailvalidation.abstractapi.com/v1/')
            && $request['api_key'] === 'test-key');
    }

    public function test_when_abstract_cannot_answer_the_free_checks_decide(): void
    {
        config(['services.email_check.abstract_key' => 'test-key']);
        $this->fakeDns(['harbor.example' => ['mx.harbor.example']]);
        Http::fake([
            'emailvalidation.abstractapi.com/*' => Http::response(['error' => ['message' => 'Quota reached']], 429),
            self::API => Http::response(['disposable' => false]),
        ]);

        $this->register('first@harbor.example')->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, User::count());
    }
}
