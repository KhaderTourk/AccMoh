<?php

namespace Tests\Feature\Finance;

use App\Models\Client;
use App\Models\Currency;
use App\Models\Fund;
use App\Models\LedgerEntry;
use App\Models\PartyBalanceMemo;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\DrawerCheckpoint;
use App\Support\Rates;
use App\Support\TenantContext;
use Database\Seeders\FinanceCatalogSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «طابق الرصيد» ونقطة المطابقة لكل درج (6/12/2026). */
class DrawerReconcileTest extends TestCase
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

    public function test_checkpoint_then_backdated_payment_is_reviewable(): void
    {
        $ils = Currency::byCode('ILS');
        $cash = PaymentMethod::query()->where('slug', 'cash')->firstOrFail();
        $fund = Fund::business();
        $client = Client::query()->create(['name' => 'زبون المطابقة', 'is_active' => true]);

        $this->actingAs($this->user)->post(route('cp.payments.store', ['direction' => 'incoming']), [
            'party_key' => 'client:'.$client->id, 'fund_id' => $fund->id, 'payment_method_id' => $cash->id, 'currency_id' => $ils->id,
            'name' => 'زبون المطابقة', 'amount' => 300, 'occurred_on' => now()->subDays(2)->format('j/n/Y'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        TenantContext::set((int) $this->user->tenant_id);
        $this->assertSame(1, LedgerEntry::query()->count());

        $page = $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $cash->id]))->assertOk();
        $page->assertSee('لسا ما طابقت')->assertSee('rcOpen');

        // فرق ← ما بتنحفظ
        $this->actingAs($this->user)->post(route('cp.balances.reconcile', ['method' => $cash->id]), ['actual' => ['ILS' => 250, 'USD' => '', 'JOD' => '']])
            ->assertSessionHasErrors('actual');
        TenantContext::set((int) $this->user->tenant_id);
        $this->assertNull(DrawerCheckpoint::get($cash->id, 'ILS'));

        // مطابق ← بتنحفظ على آخر قيد
        $this->actingAs($this->user)->post(route('cp.balances.reconcile', ['method' => $cash->id]), ['actual' => ['ILS' => 300, 'USD' => 5, 'JOD' => '']])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('error');
        TenantContext::set((int) $this->user->tenant_id);
        $cp = DrawerCheckpoint::get($cash->id, 'ILS');
        $this->assertSame((int) LedgerEntry::query()->max('id'), $cp['entry_id']);
        $this->assertEquals(300, $cp['bal']);
        $this->assertNull(DrawerCheckpoint::get($cash->id, 'USD')); // فيه فرق، ما انحفظ
        $this->assertNull(DrawerCheckpoint::get($cash->id, 'JOD')); // فاضي، ما تغيّر

        $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $cash->id]))->assertOk()
            ->assertSee('✓ مطابق')->assertSee('₪ 300.00');

        // دفعة بتاريخ قديم بعد المطابقة ← فوق الخط مع «تاريخها»، والمعادلة
        $this->actingAs($this->user)->post(route('cp.payments.store', ['direction' => 'incoming']), [
            'party_key' => 'client:'.$client->id, 'fund_id' => $fund->id, 'payment_method_id' => $cash->id, 'currency_id' => $ils->id,
            'name' => 'زبون المطابقة', 'amount' => 500, 'occurred_on' => now()->subDays(10)->format('j/n/Y'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        // «راجع الحركات»: بس اللي انضاف بعد المطابقة
        TenantContext::set((int) $this->user->tenant_id);
        [$old, $new] = LedgerEntry::query()->orderBy('id')->pluck('id')->all();
        $this->actingAs($this->user)->get(route('cp.balances.show', ['method' => $cash->id, 'cur' => 'ILS', 'new' => 1]))->assertOk()
            ->assertSee('انضافت أو انعدّلت بعد آخر مطابقة')->assertSee('data-stop="'.$new.'"', false)->assertDontSee('data-stop="'.$old.'"', false);
        $this->actingAs($this->user)->get(route('cp.balances.index'))->assertOk()->assertSee('✓ 1 من آخر مطابقة');

        // صفحة الزبون فيها التنبيه وتاريخ المطابقة
        $this->actingAs($this->user)->get(route('cp.clients.show', $client))->assertOk()->assertSee('rgSheet')->assertSee('دفعة بتاريخ قديم');

        // «بدون درج» من التنبيه: حركة رصيد للزبون، والدرج ما بيتغيّر
        TenantContext::set((int) $this->user->tenant_id);
        $before = LedgerEntry::query()->count();
        $this->actingAs($this->user)->post(route('cp.balance-memos.store'), [
            'party_key' => 'client:'.$client->id, 'party_type' => 'client', 'party_id' => $client->id, 'reason' => 'no_drawer',
            'direction' => 'owed_by_us', 'amount' => 200, 'currency_id' => $ils->id, 'memo_date' => now()->subDays(10)->format('j/n/Y'),
            'notes' => 'دفعة قديمة كانت محسوبة بمطابقة نقدي',
        ])->assertRedirect()->assertSessionHasNoErrors();
        TenantContext::set((int) $this->user->tenant_id);
        $this->assertSame($before, LedgerEntry::query()->count());
        $this->assertSame(1, PartyBalanceMemo::query()->where('reason', 'no_drawer')->count());
    }

    public function test_old_drawer_level_checkpoint_is_read_per_currency(): void
    {
        $cash = PaymentMethod::query()->where('slug', 'cash')->firstOrFail();
        \App\Models\AppSetting::put('drawer_checkpoint.'.$cash->id, json_encode(['entry_id' => 0, 'at' => now()->toIso8601String(), 'bal' => ['ILS' => 0, 'USD' => 0, 'JOD' => 0]]));
        $this->assertSame(0, DrawerCheckpoint::get($cash->id, 'USD')['entry_id']);
        DrawerCheckpoint::put($cash->id, 'USD', 5, 10);
        $this->assertSame(5, DrawerCheckpoint::get($cash->id, 'USD')['entry_id']);
        $this->assertSame(0, DrawerCheckpoint::get($cash->id, 'ILS')['entry_id']);
        $dates = DrawerCheckpoint::dates();
        $this->assertCount(3, $dates[$cash->id]);
    }
}
