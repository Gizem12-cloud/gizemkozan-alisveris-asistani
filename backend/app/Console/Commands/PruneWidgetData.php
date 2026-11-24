<?php

namespace App\Console\Commands;

use App\Models\ChatConversation;
use App\Models\WidgetEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// Sprint Bölüm 5: eski kayıtların temizliği (zamanlayıcı: her gece). KVKK: gerekenden uzun tutulmasın.
//   - widget_events: services.widget.retention.events_days günden eski olaylar (varsayılan 90).
//   - widget sohbetleri (store_id dolu): son mesajı services.widget.retention.conversations_days günden eski olanlar
//     (varsayılan 180); mesajlar cascade ile silinir. Sitenin (/api/chat, user_id) sohbetlerine dokunulmaz.
// Süreler karar bekliyor (KARARLAR.md → açık soru: saklama süresi).
class PruneWidgetData extends Command
{
    protected $signature = 'widget:prune {--dry-run : Silmeden sadece sayıları yaz}';

    protected $description = 'Eski widget olaylarını ve sohbetlerini siler (zamanlayıcı: her gece)';

    public function handle(): int
    {
        $eventsBefore = Carbon::now()->subDays((int) config('services.widget.retention.events_days', 90));
        $chatsBefore = Carbon::now()->subDays((int) config('services.widget.retention.conversations_days', 180));

        $events = WidgetEvent::where('occurred_at', '<', $eventsBefore);
        $chats = ChatConversation::whereNotNull('store_id')
            ->where('updated_at', '<', $chatsBefore)
            ->whereDoesntHave('messages', fn ($query) => $query->where('created_at', '>=', $chatsBefore));

        if ($this->option('dry-run')) {
            $this->info("Silinecek olay: {$events->count()}, silinecek widget sohbeti: {$chats->count()} (dry-run, silinmedi).");

            return self::SUCCESS;
        }

        $deletedEvents = $events->delete();
        $deletedChats = $chats->delete();

        $this->info("Silinen olay: {$deletedEvents}, silinen widget sohbeti: {$deletedChats}.");

        return self::SUCCESS;
    }
}
