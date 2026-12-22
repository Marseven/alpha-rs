<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\CreatesDomainData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Charge initiation through a PVit hosted payment link (service WEB): the
 * client is redirected to PVit, the amount is resolved server-side and a
 * single PENDING payment is stored once PVit accepted the request.
 */
class PvitGatewayTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase, CreatesDomainData, ConfiguresPvit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePvit();
    }

    private function fakeHappyPath(): void
    {
        $this->fakeLink('https://checkout.mypvit.pro/PAY1');
    }

    /** @param  array<string, mixed>  $overrides */
    private function fakeLink(mixed $url, array $overrides = []): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => $this->linkResponse($url, $overrides),
        ]);
    }

    public function test_quote_payment_redirects_to_the_pvit_checkout(): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner); // service price 50 000

        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        $payment = Payment::where('quote_id', $quote->id)->sole();
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->status);
        $this->assertEquals(50000, $payment->amount);
        $this->assertEquals($owner->id, $payment->customer_id);
        $this->assertMatchesRegularExpression('/^RS[A-Z0-9]{14}$/', $payment->reference);
    }

    public function test_link_request_follows_the_pvit_contract(): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY']);
        $reference = Payment::where('quote_id', $quote->id)->value('reference');

        Http::assertSent(function (Request $request) use ($reference) {
            return $request->url() === 'https://api.pvit.test/LINKCODE/link'
                && $request->method() === 'POST'
                && $request->header('X-Secret') === [$this->pvitSecret]
                && $request['amount'] === 50000
                && $request['reference'] === $reference
                && $request['service'] === 'WEB'
                && $request['transaction_type'] === 'PAYMENT'
                && $request['merchant_operation_account_code'] === 'ACC_AIRTEL'
                && $request['callback_url_code'] === 'CALLBACK1'
                && $request['success_redirection_url_code'] === 'SUCCESS1'
                && $request['failed_redirection_url_code'] === 'FAILURE1'
                && $request['owner_charge'] === 'CUSTOMER'
                && $request['owner_charge_operator'] === 'CUSTOMER';
        });
    }

    public function test_secret_is_renewed_with_a_form_body_and_cached(): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();

        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY']);
        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY']);

        $renewals = Http::recorded(fn (Request $r) => str_contains($r->url(), '/renew-secret'));
        $this->assertCount(1, $renewals, 'The 1-hour secret must be reused, not renewed per call.');
        [$request] = $renewals->first();
        $this->assertSame('https://api.pvit.test/v2/SECRETCODE/renew-secret', $request->url(), 'No password in the URL.');
        $this->assertTrue($request->isForm());
        $this->assertSame('ACC_AIRTEL', $request['operationAccountCode']);
        $this->assertSame('rotation-password', $request['password']);
    }

    public function test_an_expired_secret_is_renewed_once_and_the_call_retried(): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => Http::sequence()
                ->push(['message' => 'Unauthorized'], 401)
                ->push(['url' => 'https://checkout.mypvit.pro/PAY2', 'status' => 'SUCCESS', 'statusCode' => 200]),
        ]);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY2');

        $this->assertCount(2, Http::recorded(fn (Request $r) => str_contains($r->url(), '/renew-secret')));
    }

    public function test_an_error_payload_is_not_a_success(): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => Http::response(['status' => 'FAILED', 'statusCode' => 400, 'message' => 'Invalid operator'], 400),
        ]);
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)
            ->from('/quote/payment/' . $quote->id)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('/quote/payment/' . $quote->id)
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
    }

    public function test_a_success_without_checkout_url_is_not_a_success(): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => Http::response(['status' => 'SUCCESS', 'statusCode' => 200]),
        ]);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
    }

    /**
     * Production 2026-12-17: the redirect URLs could not be created in the PVit
     * dashboard. Without them the link is still requested, the fields are left
     * out rather than sent empty, and the outcome is read from the status API.
     */
    public function test_link_request_leaves_out_redirect_codes_that_are_not_configured(): void
    {
        $this->fakeHappyPath();
        config(['services.pvit.success_url_code' => null, 'services.pvit.failure_url_code' => '']);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/link')
            && $request['callback_url_code'] === 'CALLBACK1'
            && ! array_key_exists('success_redirection_url_code', $request->data())
            && ! array_key_exists('failed_redirection_url_code', $request->data()));
    }

    /** The form given by docs.mypvit.pro: camelCase keys, numeric statusCode. */
    public function test_the_documented_camel_case_answer_is_read(): void
    {
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => fn (Request $request) => Http::response([
                'url' => 'https://checkout.mypvit.pro/PAY23102400001',
                'merchantReferenceId' => $request['reference'],
                'status' => 'SUCCESS',
                'statusCode' => 200,
            ]),
        ]);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY23102400001');

        $this->assertSame(1, Payment::count());
    }

    /**
     * Production 2026-12-17, lab mode: PVit simulated the transaction itself
     * and answered our redirect code instead of a checkout page. The charge is
     * recorded and the client sent to the return page, which asks the status
     * API.
     */
    #[DataProvider('redirectCodes')]
    public function test_a_redirect_code_in_place_of_the_link_sends_the_client_to_the_return_page(string $code): void
    {
        $this->fakeLink($code);
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $response = $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY']);

        $payment = Payment::where('quote_id', $quote->id)->sole();
        $response->assertRedirect(route('payment.return', ['reference' => $payment->reference]));
        $this->assertSame(PaymentStatus::Pending->value, (int) $payment->status);
        $this->assertEquals(50000, $payment->amount);
    }

    /** While it is pending, a second click goes back to the return page: no second charge. */
    public function test_a_second_click_on_a_charge_processed_by_pvit_does_not_open_another(): void
    {
        $this->fakeLink('SUCCESS1');
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY']);
        $payment = Payment::where('quote_id', $quote->id)->sole();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect(route('payment.return', ['reference' => $payment->reference]));

        $this->assertSame(1, Payment::where('quote_id', $quote->id)->count());
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/link')));
    }

    /** @return array<string, array{string}> */
    public static function redirectCodes(): array
    {
        return ['success code' => ['SUCCESS1'], 'failure code' => ['FAILURE1']];
    }

    public function test_a_short_key_is_opened_on_the_pvit_checkout(): void
    {
        $this->fakeLink('Ab12_cd-34');
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/Ab12_cd-34');

        $payment = Payment::where('quote_id', $quote->id)->sole();
        $this->assertSame('https://checkout.mypvit.pro/Ab12_cd-34', Cache::get('payment:link:' . $payment->reference));
    }

    public function test_the_checkout_address_is_configurable(): void
    {
        config(['services.pvit.checkout_base_url' => 'https://checkout.pvit.test/']);
        $this->fakeLink('KEY42');
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.pvit.test/KEY42');
    }

    #[DataProvider('unusableLinks')]
    public function test_an_unusable_link_is_refused(mixed $url): void
    {
        $this->fakeLink($url);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
    }

    /** @return array<string, array{mixed}> */
    public static function unusableLinks(): array
    {
        return [
            'empty' => [''],
            'plain http' => ['http://checkout.mypvit.pro/PAY1'],
            'https without host' => ['https://'],
            'script' => ['javascript:alert(1)'],
            'relative path' => ['../admin'],
            'space' => ['PAY 1'],
            'key too long' => [str_repeat('A', 65)],
            'number' => [12345],
            'credentials before the host' => ['https://checkout.mypvit.pro@evil.example/PAY1'],
            'key with a trailing newline' => ["KEY42\n"],
        ];
    }

    #[DataProvider('unacceptedAnswers')]
    public function test_an_answer_that_is_not_a_success_is_refused(array $overrides): void
    {
        $this->fakeLink('https://checkout.mypvit.pro/PAY1', $overrides);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unacceptedAnswers(): array
    {
        return [
            'failed status' => [['status' => 'FAILED']],
            'no status' => [['status' => null]],
            'error status_code' => [['status_code' => '400']],
            'error statusCode' => [['status_code' => null, 'statusCode' => 500]],
            'another reference' => [['merchant_reference_id' => 'RSOTHER00000000']],
            'another reference, camelCase' => [['merchant_reference_id' => null, 'merchantReferenceId' => 'RSOTHER00000000']],
            'empty reference hiding another' => [['merchant_reference_id' => '', 'merchantReferenceId' => 'RSOTHER00000000']],
            'conflicting status codes' => [['status_code' => '200', 'statusCode' => 500]],
        ];
    }

    public function test_missing_configuration_aborts_before_calling_pvit(): void
    {
        Http::fake();
        config(['services.pvit.url_code_link' => null, 'services.pvit.secret_password' => null]);
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    public function test_a_network_failure_is_reported_without_a_500(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
    }

    public function test_a_double_click_reuses_the_pending_payment_and_its_link(): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);

        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])->assertRedirect('https://checkout.mypvit.pro/PAY1');
        $this->actingAs($owner)->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])->assertRedirect('https://checkout.mypvit.pro/PAY1');

        $this->assertSame(1, Payment::where('quote_id', $quote->id)->count());
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/link')));
    }

    public function test_folder_payment_charges_service_price_plus_folder_price(): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();
        $folder = $this->makeFolder($owner); // service price 50 000
        $folder->price = 2500;
        $folder->save();

        $this->actingAs($owner)
            ->post('/folder/pay/' . $folder->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('https://checkout.mypvit.pro/PAY1');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/link') && $r['amount'] === 52500);
        $this->assertEquals(52500, Payment::where('folder_id', $folder->id)->value('amount'));
    }

    public function test_nothing_is_sent_to_pvit_when_there_is_no_amount_to_charge(): void
    {
        Http::fake();
        $service = $this->makeService();
        $service->price = '0';
        $service->save();
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post('/quote/pay/' . $this->makeQuote($owner, $service)->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    public function test_a_client_cannot_pay_someone_elses_quote(): void
    {
        Http::fake();
        $quote = $this->makeQuote($this->makeUser());

        $this->actingAs($this->makeUser())
            ->post('/quote/pay/' . $quote->id)
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_payment_cannot_be_started_by_a_get_request(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->get('/quote/pay/' . $this->makeQuote($owner)->id)
            ->assertMethodNotAllowed();
    }

    public function test_secrets_never_reach_the_logs(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message . ' ' . json_encode($e->context);
        });
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => Http::response(['status' => 'FAILED'], 400),
        ]);
        $owner = $this->makeUser();

        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY']);

        $this->assertNotEmpty($logged, 'The attempt must be traced.');
        $all = implode("\n", $logged);
        $this->assertStringNotContainsString($this->pvitSecret, $all);
        $this->assertStringNotContainsString('rotation-password', $all);
    }

    /** @return array<string, array{int}> */
    public static function settledQuoteStatuses(): array
    {
        return ['paid' => [5], 'processed' => [6]];
    }

    /** Security review: a settled quote must not be charged (and regressed) again. */
    #[DataProvider('settledQuoteStatuses')]
    public function test_a_settled_quote_is_not_charged_again(int $status): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $quote->status = $status;
        $quote->save();

        $this->actingAs($owner)
            ->from('/quote/payment/' . $quote->id)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertRedirect('/quote/payment/' . $quote->id)
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
    }

    /** Security review: two simultaneous clicks must not open two charges. */
    public function test_a_concurrent_click_does_not_open_a_second_charge(): void
    {
        $this->fakeHappyPath();
        $owner = $this->makeUser();
        $quote = $this->makeQuote($owner);
        $inFlight = Cache::lock('payment:init:quote:' . $quote->id, 30);
        $this->assertTrue($inFlight->get());

        $this->actingAs($owner)
            ->post('/quote/pay/' . $quote->id, ['operator' => 'AIRTEL_MONEY'])
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, Payment::count());
        $inFlight->release();
    }

    /** Security review: PVit error bodies may echo the payer's number. */
    public function test_a_phone_number_in_a_pvit_error_is_not_logged(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message . ' ' . json_encode($e->context);
        });
        Http::fake([
            'api.pvit.test/v2/SECRETCODE/renew-secret*' => $this->secretResponse(),
            'api.pvit.test/LINKCODE/link*' => Http::response(['status' => 'FAILED', 'message' => 'Account 074123456 is blocked'], 422),
        ]);
        $owner = $this->makeUser();

        $this->actingAs($owner)->post('/quote/pay/' . $this->makeQuote($owner)->id, ['operator' => 'AIRTEL_MONEY']);

        $all = implode("\n", $logged);
        $this->assertStringContainsString('HTTP 422', $all);
        $this->assertStringNotContainsString('074123456', $all);
    }
}
