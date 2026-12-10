<?php

namespace Tests\Feature\Finance;

use App\Models\CashPayment;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Fund;
use App\Models\LedgerEntry;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\DrawerCheckpoint;
use App\Support\Rates;
use App\Support\TenantContext;
use Database\Seeders\FinanceCatalogSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «⚑ وقفت هون» ووقت الإضافة وتاريخ الإلغاء (10/12/2026). */
class DrawerStopTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(FinanceCatalogSeeder::class);
        $this->user = User::query()->where('email', 'admin@example.com')->firstOrFail();
        Fund::withoutGlobalScopes()->whereNull('tenant_id')->update(['tenant_id' => $this->user->tenant_id]);
        TenantContext::set((int) $this->user->tenant_id);
        Rates::forget();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        Rates::forget();
        parent::tearDown();
    }

    protected function pay(PaymentMethod $m, Client $c, float $amount, string $date): void
    {
        $this->actingAs($this->user)->post(route('cp.payments.store', ['direction' => 'incoming']), [
            'party_key' => 'client:'.$c->id, 'fund_id' => Fund::business()->id, 'payment_method_id' => $m->id,
            'currency_id' => Currency::byCode('ILS')->id, 'name' => $c->name, 'amount' => $amount, 'occurred_on' => $date,
        ])->assertRedirect()->assertSessionHasNoErrors();
        TenantContext::set((int) $this->user->tenant_id);
    }

    public function test_edit_reversal_keeps_original_date(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $client = Client::query()->create(['name' => 'عصام', 'is_active' => true]);
        $this->pay($bank, $client, 300, '1/6/2029');
        $payment = CashPayment::query()->firstOrFail();

        app(\App\Services\Finance\CashPaymentService::class)->update($payment, [
            'fund_id' => $payment->fund_id, 'payment_method_id' => $bank->id, 'currency_id' => $payment->currency_id,
            'name' => 'عصام', 'amount' => 300, 'occurred_on' => '2026-06-01',
        ]);

        $rev = LedgerEntry::query()->where('is_reversal', true)->firstOrFail();
        $this->assertSame('2029-06-01', $rev->occurred_on->toDateString());
        $this->assertSame(0.0, (float) LedgerEntry::query()->whereDate('occurred_on', '2029-06-01')->sum('amount'));
    }

    public function test_stop_marker_line_and_drop_on_delete(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $cash = PaymentMethod::query()->where('slug', 'cash')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون الكشف', 'is_active' => true]);
        $this->pay($bank, $client, 100, now()->subDays(2)->format('j/n/Y'));
        $this->pay($bank, $client, 200, now()->subDay()->format('j/n/Y'));
        $this->pay($bank, $client, 50, now()->format('j/n/Y'));
        [$a, $b, $c] = LedgerEntry::query()->orderBy('id')->pluck('id')->all();

        // النقدي ما فيه «وقفت هون»
        $this->actingAs($this->user)->post(route('cp.balances.stop', ['method' => $cash->id]), ['entry_id' => $a])->assertNotFound();

        $this->actingAs($this->user)->post(route('cp.balances.stop', ['method' => $bank->id]), ['entry_id' => $b])->assertRedirect();
        TenantContext::set((int) $this->user->tenant_id);
        $cp = DrawerCheckpoint::get($bank->id, 'ILS');
        $this->assertSame('stop', $cp['kind']);
        $this->assertSame($b, $cp['entry_id']);
        $this->assertEquals(300, $cp['bal']);

        $page = $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $bank->id, 'cur' => 'ILS']))->assertOk();
        $page->assertSee('⚑ وقفت هون')->assertSee('rc-stop', false)->assertSee('انضافت ')->assertSee('rcStopMenu', false);
        $this->actingAs($this->user)->get(route('cp.balances.index'))->assertOk()->assertSee('1 جديدة');

        // الحركة اللي عليها الخط انحذفت ← الخط بينزل للي قبلها
        TenantContext::set((int) $this->user->tenant_id);
        app(\App\Services\Finance\CashPaymentService::class)->delete(CashPayment::query()->whereKey(LedgerEntry::find($b)->related_id)->firstOrFail());
        $eff = DrawerCheckpoint::effective($bank->id, Currency::byCode('ILS')->id, DrawerCheckpoint::get($bank->id, 'ILS'));
        $this->assertSame($a, $eff['entry_id']);
        $this->assertEquals(100, $eff['bal']);

        // المطابقة بعدها بتغلب
        $this->actingAs($this->user)->post(route('cp.balances.reconcile', ['method' => $bank->id]), ['actual' => ['ILS' => 150]])->assertSessionHasNoErrors();
        TenantContext::set((int) $this->user->tenant_id);
        $this->assertSame('match', DrawerCheckpoint::get($bank->id, 'ILS')['kind']);
        $this->assertSame($c + 1, DrawerCheckpoint::get($bank->id, 'ILS')['entry_id']);
    }

    public function test_future_dated_row_gets_tag(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون', 'is_active' => true]);
        $this->pay($bank, $client, 300, '1/6/2029');
        $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $bank->id]))->assertOk()->assertSee('تاريخ بالمستقبل');
    }
}
