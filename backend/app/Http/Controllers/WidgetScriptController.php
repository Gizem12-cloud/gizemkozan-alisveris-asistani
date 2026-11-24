<?php

namespace App\Http\Controllers;

// widget.js'i Laravel üzerinden sunar (Tur 0 kararı: B yöntemi — loader fetch ile çeker, CORS gerekir;
// public/ altındaki dosyalar Laravel'e uğramadığı için header eklenemiyordu). CORS: WidgetCors.
class WidgetScriptController extends Controller
{
    public function __invoke()
    {
        $path = config('services.widget.script_path');

        if (! is_string($path) || ! is_file($path)) {
            return response()->json(['message' => 'Widget bulunamadı.'], 404);
        }

        return response(file_get_contents($path), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            // Sabit dosya adı: kısa önbellek, yeni build birkaç dakikada yayılsın.
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
