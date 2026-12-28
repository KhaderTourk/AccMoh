<?php

namespace App\Services\Finance;

use App\Enums\PaymentDirection;
use App\Enums\TransactionType;
use App\Exceptions\FinanceException;
use App\Models\CashPayment;
use App\Models\Client;
use App\Models\FamilyMember;
use App\Models\FinancialAuditLog;
use App\Models\Fund;
use App\Models\Person;
use App\Models\Vendor;
use App\Support\Money;
use App\Support\PaymentFx;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CashPaymentService
{
    public function __construct(
        protected FinancialLedgerService $ledger,
        protected BalanceService $balances,
    ) {}

    public function record(array $data): CashPayment
    {
        $direction = $data['direction'] instanceof PaymentDirection
            ? $data['direction']
            : PaymentDirection::from($data['direction']);

        $pricing = PaymentFx::resolve($data);
        $party = $this->resolveParty($data);
        $fundId = (int) ($data['fund_id'] ?? $this->defaultFundId($party));
        $name = trim((string) ($data['name'] ?? ($party instanceof Client ? $party->personName() : $party?->name) ?? ''));
        if ($name === '') {
            throw new FinanceException('اسم الدفعة مطلوب.');
        }

        // الدرج بيتحرّك بالعملة اللي فعلاً انصرفت (16/11/2026): 5 $ من درج الدولار بتنزل 5 $ منه،
        // ورصيد الطرف بيضل بالشيكل بسعر الصرف المدخل (amount على الدفعة).
        [$drawerCurrencyId, $drawerAmount] = self::drawerMoney($pricing);

        return DB::transaction(function () use ($data, $direction, $pricing, $party, $fundId, $name, $drawerCurrencyId, $drawerAmount) {
            if ($direction === PaymentDirection::Outgoing) {
                $this->balances->assertSufficient(
                    $fundId,
                    (int) $data['payment_method_id'],
                    $drawerCurrencyId,
                    $drawerAmount
                );
            }

            $payment = CashPayment::query()->create([
                'direction' => $direction,
                'kind' => self::kindFor($direction, $party, $data['kind'] ?? null),
                'fund_id' => $fundId,
                'payment_method_id' => $data['payment_method_id'],
                'currency_id' => $pricing['currency_id'],
                'amount' => $pricing['amount'],
                'source_amount' => $pricing['source_amount'],
                'exchange_rate' => $pricing['exchange_rate'],
                'fx_currency_id' => $pricing['fx_currency_id'],
                'name' => $name,
                'account_holder_name' => $data['account_holder_name'] ?? null,
                'party_type' => $party?->getMorphClass(),
                'party_id' => $party?->getKey(),
                'occurred_on' => $data['occurred_on'] ?? $data['payment_date'] ?? $data['expense_date'] ?? now()->toDateString(),
                'notes' => $data['notes'] ?? null,
                'ledger_group_id' => 'pending',
                'is_reversed' => false,
            ]);

            $signed = $direction === PaymentDirection::Incoming
                ? $drawerAmount
                : Money::neg($drawerAmount);

            $groupId = $this->ledger->post([[
                'type' => $direction === PaymentDirection::Incoming
                    ? TransactionType::IncomingPayment
                    : TransactionType::OutgoingPayment,
                'fund_id' => $fundId,
                'payment_method_id' => $data['payment_method_id'],
                'currency_id' => $drawerCurrencyId,
                'amount' => $signed,
                'occurred_on' => $payment->occurred_on,
                'description' => $direction->label().' — '.$name,
                'notes' => $data['notes'] ?? null,
                'related' => $payment,
            ]]);

            $payment->update(['ledger_group_id' => $groupId]);
            FinancialAuditLog::record('created', $payment, [
                'direction' => $direction->value,
                'amount' => $pricing['amount'],
            ]);

            return $payment->fresh(['party', 'fund', 'currency', 'paymentMethod', 'fxCurrency']);
        });
    }

    /**
     * The drawer side of a payment: the foreign currency and amount actually paid when the
     * payment was entered in USD/JOD, otherwise the payment's own currency and amount.
     *
     * @param  array{amount: string, source_amount: string|null, fx_currency_id: int|null, currency_id: int}  $pricing
     * @return array{0: int, 1: string}
     */
    public static function drawerMoney(array $pricing): array
    {
        if (filled($pricing['fx_currency_id'] ?? null) && filled($pricing['source_amount'] ?? null)) {
            return [(int) $pricing['fx_currency_id'], Money::of($pricing['source_amount'])];
        }

        return [(int) $pricing['currency_id'], Money::of($pricing['amount'])];
    }

    /** «استرداد» is an outgoing payment to a client; «سلفة» an outgoing payment to a worker or supplier. */
    public static function kindFor(PaymentDirection $direction, mixed $party, ?string $kind): ?string
    {
        if ($direction !== PaymentDirection::Outgoing) {
            return null;
        }

        return match (true) {
            $kind === 'refund' && $party instanceof Client => 'refund',
            $kind === 'advance' && $party instanceof \App\Models\Vendor => 'advance',
            default => null,
        };
    }

    public function update(CashPayment $payment, array $data): CashPayment
    {
        if ($payment->is_reversed) {
            throw new FinanceException('لا يمكن تعديل دفعة ملغاة.');
        }

        return DB::transaction(function () use ($payment, $data) {
            $this->reverse($payment, $data['occurred_on'] ?? now()->toDateString());

            $data['direction'] = $data['direction'] ?? $payment->direction;
            $data['kind'] = array_key_exists('kind', $data) ? $data['kind'] : $payment->kind;
            $data['party_type'] = $data['party_type'] ?? $this->partyKey($payment);
            $data['party_id'] = $data['party_id'] ?? $payment->party_id;

            $new = $this->record($data);
            // النسخة الجديدة مربوطة بالقديمة (28/12/2026)
            \App\Support\MovementHistory::record($new, $payment);
            // «وقفت هون» على الحركة المعدّلة بتضل عليها (28/12/2026)
            \App\Support\DrawerCheckpoint::follow($payment->ledger_group_id, $new->ledger_group_id);

            return $new;
        });
    }

    public function reverse(CashPayment $payment, $occurredOn = null): void
    {
        if ($payment->is_reversed) {
            throw new FinanceException('هذه الدفعة ملغاة مسبقاً.');
        }

        DB::transaction(function () use ($payment, $occurredOn) {
            $this->ledger->reverseGroup(
                $payment->ledger_group_id,
                $payment,
                'إلغاء '.$payment->direction->label().' — '.$payment->name,
                $occurredOn ?? now()->toDateString()
            );
            $payment->update([
                'is_reversed' => true,
                'reversed_at' => now(),
            ]);
            FinancialAuditLog::record('reversed', $payment);
        });
    }

    public function delete(CashPayment $payment): void
    {
        $this->reverse($payment);
    }

    protected function resolveParty(array $data): ?Model
    {
        $type = $data['party_type'] ?? null;
        $id = $data['party_id'] ?? null;
        if (! filled($type) || ! filled($id)) {
            return null;
        }

        return match ($type) {
            'client', Client::class => Client::query()->findOrFail($id),
            'person', Person::class, FamilyMember::class => Person::query()->findOrFail($id),
            'vendor', Vendor::class => Vendor::query()->findOrFail($id),
            default => throw new FinanceException('نوع الطرف غير معروف.'),
        };
    }

    protected function defaultFundId(?Model $party): int
    {
        if ($party instanceof Person) {
            return Fund::family()->id;
        }

        if (tenantBusinessEnabled()) {
            $business = Fund::query()->where('slug', 'business')->first();
            if ($business) {
                return $business->id;
            }
        }

        return Fund::family()->id;
    }

    protected function partyKey(CashPayment $payment): ?string
    {
        return match ($payment->party_type) {
            'client', Client::class => 'client',
            'person', Person::class, FamilyMember::class => 'person',
            'vendor', Vendor::class => 'vendor',
            default => $payment->party_type,
        };
    }
}
