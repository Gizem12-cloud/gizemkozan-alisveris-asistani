<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

// widget.js'i Laravel üzerinden sunar (Tur 0 kararı: B yöntemi — loader fetch ile çeker, CORS gerekir;
// public/ altındaki dosyalar Laravel'e uğramadığı için header eklenemiyordu). CORS: WidgetCors.
//
// Mimari revizyon 7 (demo kontrolü B6: tarayıcı disk önbelleğinde eski sürüm kalıyordu): ETag = dosya içeriğinin özeti +
// "no-cache" (önbellekte tutulur ama her kullanımda sunucuya sorulur). Değişmediyse 304 (gövde yok, hızlı); yeni build'de
// ilk istekte yeni dosya. İzleme kodu (mağaza panelinde, sabit adres) değişmeden çalışır.
class WidgetScriptController extends Controller
{
    public function __invoke(Request $request)
    {
        $path = config('services.widget.script_path');

        if (! is_string($path) || ! is_file($path)) {
            return response()->json(['message' => 'Widget bulunamadı.'], 404);
        }

        $etag = '"'.hash_file('sha256', $path).'"';
        $headers = [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, no-cache',
            'ETag' => $etag,
        ];

        $sent = array_map('trim', explode(',', (string) $request->headers->get('If-None-Match', '')));
        if (in_array($etag, $sent, true) || in_array('W/'.$etag, $sent, true)) {
            return response('', 304, $headers);
        }

        return response(file_get_contents($path), 200, $headers);
    }
}
