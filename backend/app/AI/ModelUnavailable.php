<?php

namespace App\AI;

use RuntimeException;

// Mimari revizyon 2: model cevap veremedi (bağlantı, zaman aşımı, sağlayıcı hatası, bütçe). Çağıran yedek cevaba düşer
// ("Şu an cevap veremiyorum…"); ayrıntı iz kaydında ve log'da.
class ModelUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly string $outcome = 'error', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
