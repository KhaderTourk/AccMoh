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

    protected function mark(PaymentMethod $m, int $entryId): void
    {
        $this->actingAs($this->user)->post(route('cp.balances.stop', ['method' => $m->id]), ['entry_id' => $entryId])->assertRedirect()->assertSessionMissing('error');
        TenantContext::set((int) $this->user->tenant_id);
    }

    protected function lineOf(PaymentMethod $m, string $code = 'ILS'): ?array
    {
        TenantContext::set((int) $this->user->tenant_id);
        $rows = LedgerEntry::query()->where('payment_method_id', $m->id)->where('currency_id', Currency::byCode($code)->id)->get();

        return DrawerCheckpoint::line($rows, DrawerCheckpoint::stop($m->id, $code));
    }

    public function test_line_sits_on_chosen_row_even_when_entered_out_of_order(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون الكشف', 'is_active' => true]);
        // ترتيب الإدخال غير ترتيب التاريخ
        foreach ([[10, 0], [20, 3], [30, 2], [40, 5]] as [$amount, $ago]) {
            $this->pay($bank, $client, $amount, now()->subDays($ago)->format('j/n/Y'));
        }
        [$e10, $e20, $e30, $e40] = LedgerEntry::query()->orderBy('id')->pluck('id')->all();
        $this->mark($bank, $e20);

        $line = $this->lineOf($bank);
        $this->assertSame($e20, $line['id']);
        $this->assertEqualsCanonicalizing([$e10, $e30], array_keys($line['above']));
        $this->assertSame([], $line['late']); // 40 كانت موجودة وقت العلامة
        $this->assertSame(2, $line['new']);

        // حركة جديدة بتاريخ أقدم من العلامة ← تحت الخط بمكانها، وبتنعد جديدة
        $this->pay($bank, $client, 50, now()->subDays(6)->format('j/n/Y'));
        $line = $this->lineOf($bank);
        $this->assertCount(1, $line['late']);
        $this->assertSame(3, $line['new']);
        $html = $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $bank->id, 'cur' => 'ILS']))->assertOk()
            ->assertSee('3 جديدة بعدها')->assertSee('جديدة بتاريخ قديم')->getContent();
        $pos = fn ($id) => strpos($html, 'data-stop="'.$id.'"');
        $at = strpos($html, 'rc-line stop');
        $this->assertTrue($pos($e10) < $pos($e30) && $pos($e30) < $at && $at < $pos($e20) && $pos($e20) < $pos($e40));
        $this->actingAs($this->user)->get(route('cp.balances.index'))->assertOk()->assertSee('3 جديدة');
    }

    public function test_line_follows_edit_and_drops_on_delete(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون', 'is_active' => true]);
        $this->pay($bank, $client, 100, now()->subDays(2)->format('j/n/Y'));
        $this->pay($bank, $client, 200, now()->subDay()->format('j/n/Y'));
        [$a, $b] = LedgerEntry::query()->orderBy('id')->pluck('id')->all();
        $this->mark($bank, $b);
        $service = app(\App\Services\Finance\CashPaymentService::class);

        $payment = CashPayment::query()->findOrFail(LedgerEntry::find($b)->related_id);
        $new = $service->update($payment, ['fund_id' => $payment->fund_id, 'payment_method_id' => $bank->id, 'currency_id' => $payment->currency_id,
            'name' => 'زبون', 'amount' => 250, 'occurred_on' => $payment->occurred_on->toDateString()]);
        $line = $this->lineOf($bank);
        $this->assertSame((int) LedgerEntry::query()->where('group_id', $new->ledger_group_id)->value('id'), $line['id']);

        $service->delete($new);
        $line = $this->lineOf($bank);
        $this->assertSame($a, $line['id']);
        $this->assertSame(0, $line['new']);
    }

    public function test_stop_and_match_and_currencies_are_independent(): void
    {
        $cash = PaymentMethod::query()->where('slug', 'cash')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون', 'is_active' => true]);
        $this->pay($cash, $client, 100, now()->subDay()->format('j/n/Y'));
        $ils = LedgerEntry::query()->firstOrFail();
        app(\App\Services\Finance\FinancialLedgerService::class)->post([['type' => 'adjustment', 'fund_id' => $ils->fund_id, 'payment_method_id' => $cash->id,
            'currency_id' => Currency::byCode('USD')->id, 'amount' => 40, 'occurred_on' => now()->toDateString(), 'description' => 'دولار']]);
        $usd = LedgerEntry::query()->orderByDesc('id')->firstOrFail();

        $this->actingAs($this->user)->post(route('cp.balances.reconcile', ['method' => $cash->id]), ['actual' => ['ILS' => 100]])->assertSessionHasNoErrors();
        $this->mark($cash, $ils->id); // النقدي كمان
        $this->assertEquals(100, DrawerCheckpoint::get($cash->id, 'ILS')['bal']);
        $this->assertSame($ils->id, DrawerCheckpoint::stop($cash->id, 'ILS')['entry_id']);
        $this->assertNull(DrawerCheckpoint::stop($cash->id, 'USD'));
        $this->assertCount(1, DrawerCheckpoint::dates()[$cash->id]);

        $this->mark($cash, $usd->id);
        $this->actingAs($this->user)->post(route('cp.balances.reconcile', ['method' => $cash->id]), ['actual' => ['USD' => 40]])->assertSessionHasNoErrors();
        TenantContext::set((int) $this->user->tenant_id);
        $this->assertSame($usd->id, DrawerCheckpoint::stop($cash->id, 'USD')['entry_id']);
        $this->assertSame($ils->id, DrawerCheckpoint::stop($cash->id, 'ILS')['entry_id']);

        // كل عملة بصفحتها بس، والدرج بيفتح على آخر عملة
        $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $cash->id, 'cur' => 'USD']))->assertOk()
            ->assertSee('data-stop="'.$usd->id.'"', false)->assertDontSee('data-stop="'.$ils->id.'"', false)->assertCookie('drawer_cur_'.$cash->id, 'USD');
        $this->actingAs($this->user)->withCookie('drawer_cur_'.$cash->id, 'USD')->get(route('cp.balances.show', ['method' => $cash->id]))->assertSee('طابق الدولار');
    }

    public function test_reads_old_shared_key(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون', 'is_active' => true]);
        $this->pay($bank, $client, 100, now()->format('j/n/Y'));
        $id = (int) LedgerEntry::query()->value('id');
        \App\Models\AppSetting::put('drawer_checkpoint.'.$bank->id, json_encode(['entry_id' => 0, 'at' => '2026-12-07T16:08:58+02:00', 'bal' => ['ILS' => 5]]));
        \App\Models\AppSetting::put('drawer_checkpoint.'.$bank->id.'.ILS', json_encode(['entry_id' => $id, 'at' => '2026-12-19T16:27:27+02:00', 'bal' => 100, 'kind' => 'stop']));
        $this->assertSame($id, DrawerCheckpoint::stop($bank->id, 'ILS')['entry_id']);
        $this->assertEquals(5, DrawerCheckpoint::get($bank->id, 'ILS')['bal']); // المطابقة القديمة رجعت تبيّن
        // مطابقة جديدة ما بتمسح العلامة القديمة
        $this->actingAs($this->user)->post(route('cp.balances.reconcile', ['method' => $bank->id]), ['actual' => ['ILS' => 100]])->assertSessionHasNoErrors();
        TenantContext::set((int) $this->user->tenant_id);
        $this->assertSame($id, DrawerCheckpoint::stop($bank->id, 'ILS')['entry_id']);
        $this->assertEquals(100, DrawerCheckpoint::get($bank->id, 'ILS')['bal']);
    }

    public function test_future_dated_row_gets_tag(): void
    {
        $bank = PaymentMethod::query()->where('slug', 'bank')->firstOrFail();
        $client = Client::query()->create(['name' => 'زبون', 'is_active' => true]);
        $this->pay($bank, $client, 300, '1/6/2029');
        $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $bank->id]))->assertOk()->assertSee('تاريخ بالمستقبل');
    }
}
