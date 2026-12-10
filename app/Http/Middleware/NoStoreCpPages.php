<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * صفحات لوحة التحكم ما بتنحفظ بكاش المتصفح، عشان زر «رجوع» يجيب الأرقام بعد آخر تعديل
 * (طلب م. محمد 10/12/2026: بعد الرجوع للخلف التعديل ما كان يبيّن إلا بريفريش).
 */
class NoStoreCpPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') && $request->is('cp', 'cp/*')
            && str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
