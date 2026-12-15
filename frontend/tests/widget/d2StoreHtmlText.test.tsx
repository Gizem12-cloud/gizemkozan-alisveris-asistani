import { describe, expect, it } from 'vitest';
import { orderSuccessText } from '../../src/widget/flows/useFlows';
import { paymentDescription } from '../../src/widget/platforms/tsoft/checkout';
import { tsoftSuccessText } from '../../src/widget/platforms/tsoft/orderSuccess';
import { decodeStoreHtml } from '../../src/widget/platforms/tsoft/placeOrder';

// D2 (2026-12-15, demo mağaza, Gizem): havale siparişinin başarı mesajı sohbette ham HTML gösterdi — "<2;p>2;Sayın
// <2;strong>2;"2; "2;<2;/strong>2;, siparişiniz …". Mağaza SUCCESSDECLERATION'ı kaçışlı saklıyor (varlıkların noktalı
// virgülü bozuk: "&lt2;"; HTML noktalı virgülsüz "&lt"yi "<" diye çözdüğü için "2;" kalıyordu); widget tek kez
// çözüyordu ve hitap kuralı kaçışlı metinde eşleşmiyordu. Beklenen: düz metin, hitap ("Sayın …," ve boş tırnaklar) yok,
// "Alışverişe dönmek için tıklayınız" yok, metindeki bağlantılar düz metin, mağazanın "[X]"i olduğu gibi; mesaj
// "Siparişiniz başarıyla kaydedildi. Teşekkür ederiz!" ile başlar. Aynı çözüm ödeme açıklamasında (DECLERATION).
// Mağazanın metnini canlıda okuyamadığımız için üç kaçış biçimi de denenir. Sipariş numarası ve tutar uydurma.

// Demo mağazadaki gerçek biçim (sohbette görünenden geri kurulmuş; ad yer tutucularıyla).
const HTML =
  '<p>Sayın <strong>"%AD% %SOYAD%"</strong>, siparişiniz başarıyla kaydedildi. Teşekkür ederiz!<br><br> <strong>Sipariş Numaranız:</strong> ' +
  '<strong><span style="font-size: small;">%SIPARIS_NO%</span></strong><br><br> Bu sipariş, havale/EFT tutarının (<strong>%TOPLAM_FIYAT% %EXCHANGE_BIRIM%</strong>) ' +
  'en geç <strong>[X] iş günü</strong> içerisinde hesabımıza ulaşmasıyla onaylanacaktır. Ayrıca siparişlerinizin durumunu üyelik panelinizdeki ' +
  '<a href="index.php?B=Siparislerim" target="_blank">"Siparişlerim"</a> bölümünden takip edebilirsiniz.<br><br> ' +
  '<a href="index.php" target="_self">Alışverişe dönmek için tıklayınız</a></p>';

const escape = (html: string) => html.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const FORMS = {
  'bozuk noktalı virgül (&lt2;)': escape(HTML).replace(/&(lt|gt|quot|amp);/g, '&$12;'),
  'kaçışlı (&lt;)': escape(HTML),
  'çift kaçışlı (&amp;lt;)': escape(escape(HTML)),
  'kaçışsız HTML': HTML,
};

const DATA = { orderNumber: 'TS900123', total: 3699.8, currency: 'TL' };
const BANK = { bank: 'Örnek Bankası', branch: 'Merkez Şube', owner: 'Örnek Mağaza Ltd.', iban: 'TR00 0000 0000 0000 0000 0012 34', accountNumber: null, currency: 'TL' };

describe('D2 — mağazanın başarı metni düz metin', () => {
  for (const [name, raw] of Object.entries(FORMS)) {
    it(`${name}: etiket / kalıntı / hitap / yönlendirme yok; sipariş no, tutar, mağazanın metni var`, () => {
      const text = orderSuccessText({ orderNumber: DATA.orderNumber, message: tsoftSuccessText(raw, DATA), bank: BANK });

      expect(text.startsWith('Siparişiniz başarıyla kaydedildi. Teşekkür ederiz!')).toBe(true);
      for (const bad of ['<', '>', '2;', 'Sayın', '""', '" "', 'Alışverişe dönmek', '&lt', '&gt', '&quot', '&amp', '%']) expect(text).not.toContain(bad);
      expect(text).toContain('Sipariş Numaranız: TS900123');
      expect(text).toContain('(3.699,80 TL)');
      expect(text).toContain('en geç [X] iş günü içerisinde');
      expect(text).toContain('"Siparişlerim" bölümünden takip edebilirsiniz.');
      expect(text).toContain('Ödemenin açıklamasına sipariş numaranı (TS900123) yazmayı unutma.');
    });
  }

  it('tam çıktı (bozuk noktalı virgül biçimi)', () => {
    expect(tsoftSuccessText(FORMS['bozuk noktalı virgül (&lt2;)'], DATA)).toBe(
      'Siparişiniz başarıyla kaydedildi. Teşekkür ederiz!\n\nSipariş Numaranız: TS900123\n\n' +
        'Bu sipariş, havale/EFT tutarının (3.699,80 TL) en geç [X] iş günü içerisinde hesabımıza ulaşmasıyla onaylanacaktır. ' +
        'Ayrıca siparişlerinizin durumunu üyelik panelinizdeki "Siparişlerim" bölümünden takip edebilirsiniz.',
    );
  });
});

describe('D2 — ödeme açıklaması (DECLERATION) aynı çözümle', () => {
  const DECLARATION = '<p>Havale ile ödemede <strong>%2 indirim</strong> uygulanır.</p><ol><li>Tutarı gönderin.</li><li>Açıklamaya sipariş numaranızı yazın.</li></ol>';

  for (const [name, raw] of Object.entries({
    'bozuk noktalı virgül': escape(DECLARATION).replace(/&(lt|gt|quot|amp);/g, '&$12;'),
    kaçışlı: escape(DECLARATION),
    'kaçışsız HTML': DECLARATION,
  })) {
    it(`${name}: düz metin, etiket ve kalıntı yok`, () => {
      const text = paymentDescription(raw)!;
      expect(text).toBe(paymentDescription(DECLARATION));
      expect(text.split('\n').filter(Boolean)).toEqual(['Havale ile ödemede %2 indirim uygulanır.', 'Tutarı gönderin.', 'Açıklamaya sipariş numaranızı yazın.']);
      for (const bad of ['<', '>', '2;', '&lt', '&gt', '&quot', '&amp']) expect(text).not.toContain(bad);
    });
  }

  it('kaçışsız metindeki düz "&lt;" gibi yazılar etiket yoksa çözülmez (HTML bozulmaz)', () => {
    expect(decodeStoreHtml('<p>Fiyat &lt; 100 TL</p>')).toBe('<p>Fiyat &lt; 100 TL</p>');
  });
});
