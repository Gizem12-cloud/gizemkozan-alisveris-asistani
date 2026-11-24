<?php

namespace App\Knowledge;

// Mimari revizyon 5: okunmuş bir bilgi sayfası (başlık, adres, düz metin).
final class StorePage
{
    public function __construct(public readonly string $title, public readonly string $url, public readonly string $text)
    {
    }
}
