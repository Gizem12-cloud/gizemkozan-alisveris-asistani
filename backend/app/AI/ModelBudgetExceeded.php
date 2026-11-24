<?php

namespace App\AI;

// Mimari revizyon 2: mağazanın günlük token bütçesi doldu (services.ai.daily_token_budget). Model çağrılmaz.
final class ModelBudgetExceeded extends ModelUnavailable
{
    public function __construct(string $message)
    {
        parent::__construct($message, 'budget_exceeded');
    }
}
