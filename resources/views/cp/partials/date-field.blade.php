{{--
    خانة التاريخ الموحّدة لكل النظام (قرار 10/12/2026، توسيع قاعدة 1/12/2026):
    نفس خانة نافذة دفعة الزبون: نص يوم/شهر/سنة + «اليوم» (بس لما يتغيّر) + زر تقويم براند.
    شغلها كله من public/assets/js/cp-date.js المحمّل بالـlayout. ممنوع حقل تاريخ المتصفح.
    المتغيرات: name، value (أي صيغة)، required، id (اختياري).
--}}
@php
    $fieldName = $name;
    $fieldValue = \App\Support\DateRange::inputValue($value ?? null);
    $todayLabel = \App\Support\DateRange::display(now());
    $fieldId = $id ?? ('d_'.preg_replace('/[^a-z0-9_]/i', '_', $fieldName).'_'.substr(md5(uniqid('', true)), 0, 5));
@endphp
<div class="cp-date">
    <input id="{{ $fieldId }}" name="{{ $fieldName }}" value="{{ $fieldValue }}" data-cp-date data-today="{{ $todayLabel }}"
           inputmode="numeric" dir="ltr" autocomplete="off" placeholder="يوم/شهر/سنة" maxlength="10"
           @if(! empty($required)) required @endif aria-label="{{ $label ?? 'التاريخ' }}">
    <button type="button" class="cp-date-today" data-cp-today @if($fieldValue === '' || $fieldValue === $todayLabel) hidden @endif>اليوم</button>
    <button type="button" class="cp-date-cal" data-cp-cal aria-label="اختار من التقويم"><span class="material-symbols-outlined">calendar_month</span></button>
</div>
