import { useEffect, useState } from 'react';
import type { WidgetConfig } from './config';
import { fetchHistoryList, formatHistoryDate, type HistoryItem } from './history';

type Props = {
  config: WidgetConfig;
  // Şu an açık sohbet (listede işaretlenir).
  currentId: number | null;
  onSelect: (id: number) => void;
  onClose: () => void;
};

// Sprint Bölüm 2: önceki sohbetlerin listesi. Biri seçilince WidgetChat mesajlarını yükler ve oradan devam edilir.
function HistoryView({ config, currentId, onSelect, onClose }: Props) {
  const [items, setItems] = useState<HistoryItem[] | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let active = true;
    fetchHistoryList(config)
      .then((list) => active && setItems(list))
      .catch(() => active && setFailed(true));

    return () => {
      active = false;
    };
  }, [config]);

  return (
    <div className="tc-history" aria-label="Önceki sohbetler">
      <div className="tc-history-head">
        <span>Önceki sohbetler</span>
        <button className="tc-header-button tc-history-back" onClick={onClose}>
          ← Sohbete dön
        </button>
      </div>
      {failed && <div className="tc-empty">Geçmiş şu an yüklenemedi, birazdan tekrar dener misin?</div>}
      {!failed && items === null && <div className="tc-empty">Yükleniyor…</div>}
      {items !== null && items.length === 0 && <div className="tc-empty">Henüz kayıtlı bir sohbet yok.</div>}
      {items !== null && items.length > 0 && (
        <ul className="tc-history-list">
          {items.map((item) => (
            <li key={item.id}>
              <button
                className={`tc-history-item${item.id === currentId ? ' tc-history-current' : ''}`}
                onClick={() => onSelect(item.id)}
              >
                <span className="tc-history-title">{item.title}</span>
                <span className="tc-history-meta">
                  {formatHistoryDate(item.lastMessageAt)} · {item.messageCount} mesaj
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export default HistoryView;
