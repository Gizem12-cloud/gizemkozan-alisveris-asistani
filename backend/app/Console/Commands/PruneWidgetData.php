<?php

namespace App\Console\Commands;

use App\Models\ChatConversation;
use App\Models\ChatTrace;
use App\Models\WidgetEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// Sprint Bölüm 5: eski kayıtların temizliği (zamanlayıcı: her gece). KVKK: gerekenden uzun tutulmasın.
//   - widget_events: services.widget.retention.events_days günden eski olaylar (varsayılan 90).
//   - widget sohbetleri (store_id dolu): son mesajı services.widget.retention.conversations_days günden eski olanlar
//     (varsayılan 180); mesajlar cascade ile silinir. Sitenin (/api/chat, user_id) sohbetlerine dokunulmaz.
//   - chat_traces (mimari revizyon 2): conversations_days günden eski model izleri.
// Süreler karar bekliyor (KARARLAR.md → açık soru: saklama süresi).
class PruneWidgetData extends Command
{
    protected $signature = 'widget:prune {--dry-run : Silmeden sadece sayıları yaz}';

    protected $description = 'Eski widget olaylarını ve sohbetlerini siler (zamanlayıcı: her gece)';

    public function handle(): int
    {
        $eventsBefore = Carbon::now()->subDays((int) config('services.widget.retention.events_days', 90));
        $chatsBefore = Carbon::now()->subDays((int) config('services.widget.retention.conversations_days', 180));

        // Bakım işi: bütün mağazalar, bağlamdan bağımsız (acrossStores) — ama sadece mağaza satırları (store_id dolu).
        $events = WidgetEvent::acrossStores()->whereNotNull('store_id')->where('occurred_at', '<', $eventsBefore);
        $chats = ChatConversation::acrossStores()->whereNotNull('store_id')
            ->where('updated_at', '<', $chatsBefore)
            ->whereDoesntHave('messages', fn ($query) => $query->withoutGlobalScopes()->where('created_at', '>=', $chatsBefore));

        // Mimari revizyon 2: model izleri (chat_traces) sohbetlerle aynı süre. Sohbeti silinenin izi zaten cascade ile gider;
        // burada sohbetsiz ya da eski izler (sitenin /api/chat izleri dahil — bunlar bizim çalışma kaydımız).
        $traces = ChatTrace::acrossStores()->where('created_at', '<', $chatsBefore);

        if ($this->option('dry-run')) {
            $this->info("Silinecek olay: {$events->count()}, silinecek widget sohbeti: {$chats->count()}, silinecek model izi: {$traces->count()} (dry-run, silinmedi).");

            return self::SUCCESS;
        }

        $deletedEvents = $events->delete();
        $deletedChats = $chats->delete();
        $deletedTraces = $traces->delete();

        $this->info("Silinen olay: {$deletedEvents}, silinen widget sohbeti: {$deletedChats}, silinen model izi: {$deletedTraces}.");

        return self::SUCCESS;
    }
}
