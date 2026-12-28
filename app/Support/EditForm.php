<?php

namespace App\Support;

use App\Enums\GoodsTakeCategory;
use App\Enums\PaymentDirection;
use App\Models\CashPayment;
use App\Models\ClientGoodsTake;
use App\Models\ClientService;
use App\Models\PartyBalanceMemo;
use App\Models\VendorCharge;
use Illuminate\Database\Eloquent\Model;

/**
 * «التعديل = نفس نافذة الإضافة» (قرار 10/12/2026): القيم اللي بتتعبّى فيها نافذة الإضافة لما نعدّل حركة،
 * ورابط الحفظ (PUT على نفس update القديم، بنفس أسماء الحقول تبع الإضافة).
 *
 * key = النوع-الرقم، وهو اللي بتستعمله صفحات التعديل القديمة لما بتحوّل للبروفايل (?edit=key).
 */
class EditForm
{
    /**
     * @return array<string, mixed>|null
     */
    public static function of(?Model $m): ?array
    {
        return match (true) {
            $m instanceof CashPayment => $m->is_reversed ? null : [
                'key' => 'payment-'.$m->id,
                'type' => 'payment',
                'out' => $m->direction === PaymentDirection::Outgoing,
                'pkind' => $m->kind,
                'method' => (int) $m->payment_method_id,
                'date' => $m->occurred_on?->format('Y-m-d'),
                'url' => route('cp.payments.update', $m),
            ] + self::money($m),
            $m instanceof ClientService => [
                'key' => 'service-'.$m->id,
                'type' => 'service',
                'svcType' => $m->service_type_id ? (int) $m->service_type_id : null,
                'title' => (string) $m->title,
                'phase' => (string) ($m->work_phase ?? ''),
                'date' => $m->service_date?->format('Y-m-d'),
                'url' => route('cp.client-services.update', $m),
            ] + self::money($m),
            $m instanceof ClientGoodsTake => [
                'key' => 'goods-'.$m->id,
                'type' => 'goods',
                'discount' => $m->title === GoodsTakeCategory::Discount->label(),
                'title' => (string) $m->title,
                'date' => $m->taken_on?->format('Y-m-d'),
                'url' => route('cp.client-goods-takes.update', $m),
            ] + self::money($m),
            $m instanceof PartyBalanceMemo => [
                'key' => 'memo-'.$m->id,
                'type' => 'memo',
                'reason' => $m->reason?->value,
                'direction' => $m->direction?->value,
                'transfer' => $m->isTransfer(),
                'date' => $m->memo_date?->format('Y-m-d'),
                'url' => route('cp.balance-memos.update', $m),
                'cur' => (int) $m->currency_id,
                'amt' => (float) $m->amount,
                'rate' => null,
                'notes' => (string) ($m->notes ?? ''),
            ],
            $m instanceof VendorCharge => [
                'key' => 'charge-'.$m->id,
                'type' => 'charge',
                'chargeType' => $m->charge_type_id ? (int) $m->charge_type_id : null,
                'title' => (string) $m->title,
                'monthly' => filled($m->subscription_id),
                'date' => $m->charge_date?->format('Y-m-d'),
                'url' => route('cp.vendor-charges.update', $m),
            ] + self::money($m),
            default => null,
        };
    }

    /**
     * المبلغ كيف انكتب: بعملة ثانية = المبلغ الأصلي وسعر الصرف وعملته، غير هيك المبلغ بالشيكل.
     *
     * @return array{cur: int, amt: float, rate: float|null, notes: string}
     */
    protected static function money(Model $m): array
    {
        $fx = filled($m->fx_currency_id ?? null) && filled($m->source_amount ?? null) && filled($m->exchange_rate ?? null);

        return [
            'cur' => (int) ($fx ? $m->fx_currency_id : $m->currency_id),
            'amt' => (float) ($fx ? $m->source_amount : $m->amount),
            'rate' => $fx ? (float) $m->exchange_rate : null,
            'notes' => (string) ($m->notes ?? ''),
        ];
    }
}
