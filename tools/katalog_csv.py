#!/usr/bin/env python3
"""JSON deneme kataloğunu (demo-giyim.json) T-Soft panelinin CSV Sihirbazı dosyalarına çevirir.

Çıktılar proje kökündeki "Claude outputs/katalog-csv/" klasörüne yazılır:
  deneme/  DENEME_URUNLERI (2 varyantlı ürün) + alt ürünleri + yollarındaki yeni kategoriler (1)
  tam/     geri kalan her şey (deneme setindeki satırlar TEKRAR YOK)
Markalar ayrı dosyayla verilmez: ürün dosyasının Marka sütunundaki marka panelde yoksa kendiliğinden oluşur.

Biçim (mağazanın kendi dışa aktarımına göre): UTF-8 BOM'lu, CRLF, ayraç noktalı virgül, ondalık virgül.
Ürün dosyasının başlıkları panelin "Bilmeniz Gerekenler" listesindeki adlarla birebir aynı (Web Servis Kodu
listede yok, panelin ürün örnek dosyasından). Katalogdaki fiyatlar KDV dahildir (sitede görünecek fiyat); ürün
ve alt ürün dosyalarındaki Satış Fiyatı / İndirimli Fiyat mağazanın dışa aktarımı gibi KDV HARİÇ (8332,5 → sitede
9.999 TL), KDV 20. "KDV Dahil Fiyat" kullanılmaz: deneme setinde "Yeni" işlem türüyle yüklenen ürünlerde dikkate
alınmadı, fiyat 0,00 kaldı (Gizem, 2026-10-20).

fiyat-guncelleme-*.csv: Web Servis Kodu + Satış Fiyatı + KDV; "Ürünleri Güncelle" işlem türüyle zaten var olan
ürünlerin fiyatını düzeltmek için (deneme: KDV Dahil Fiyat'la 0 kalan 2 ürün; tam: "Yeni" yüklemeden sonra fiyat
0 görünürse yedek).

Alt ürün fiyatı mağazadaki iki örnek gibi:
- Varyanta özel fiyatı ya da indirimi olmayan ürün: alt ürünlerde Satış Fiyatı 0 = ana ürünün fiyatı (T783 gibi;
  vitrin API'si bu varyantlarda fiyat vermiyor, senkron ürünün fiyatını kullanıyor).
- Varyanta özel fiyatı ya da indirimi olan ürün: bütün alt ürünlerinde Satış Fiyatı açık, indirimliyse
  İndirimli Fiyat da (T779 gibi; sitede "…'dan" indirimli fiyat bu ürünün alt ürünlerinden geliyor).
  Ana ürüne İndirim = 1 yazılır (ürün dosyasında İndirimli Fiyat sütunu yok).

Kullanım (proje kökünden):
  python3 -I tools/katalog_csv.py \\
      --katalog backend/database/catalogs/demo-giyim.json \\
      --magaza-kategorileri "<mağazanın kategori dışa aktarımı.csv>" \\
      --magaza-alt-urunleri "<mağazanın alt ürün dışa aktarımı.csv>" \\
      [--gorselleri-kontrol-et]
"""

import argparse
import csv
import json
import re
import sys
import urllib.request
from collections import OrderedDict
from decimal import ROUND_DOWN, ROUND_HALF_UP, Decimal
from pathlib import Path

KDV_ORANI = 20
PARA_BIRIMI = "TL"
YENI_KATEGORI_ONEKI = "GK"  # mağazanın kendi kodları T335, T340 … — GK01, GK02 … onlarla çakışmaz
DENEME_URUNLERI = [
    "LN-0008",  # Kadın > Üst Giyim > Kazak (yeni kategori GK01, üstü T340 mevcut), 2 renk × 5 beden, indirimli, açık alt ürün fiyatı
    "LN-0001",  # Kadın > Üst Giyim > Tişört (mevcut T347), 1 renk × 5 beden, alt ürünlerde Satış Fiyatı 0
]

# Katalogdaki fiyat → İndirimli Fiyat (ikisi de KDV dahil, sitede görünecek fiyatlar).
INDIRIMLER = {
    "LN-0008": "799.90",  # 999.90
    "LN-0005": "599.90",  # 749.90
    "RT-0002": "449.90",  # 549.90
    "KZ-0002": "3499.90",  # 4299.90
    "AT-0005": "1599.90",  # 1999.90
    "NH-0002": "699.90",  # 899.90
}

# Katalogda görsel yok. Fotoğraflar yerel sitenin eski ürünlerinden (Pexels, ProductSeeder'ın kategori
# aramasıyla gelenler); her biri gözle bakılıp türü ve cinsiyeti uyan ürüne verildi. Temsilîdir: renk ve
# model ürünle birebir tutmaz. None = uygun fotoğraf yok, ürün görselsiz yüklenir.
PEXELS_URL = "https://images.pexels.com/photos/{id}/pexels-photo-{id}.jpeg?auto=compress&cs=tinysrgb&w=1000"
GORSELLER = {
    # Kadın > Üst Giyim > Tişört
    "LN-0001": 6786614, "LN-0002": 10029846, "LN-0003": 7319146, "MV-0001": 7319146, "MV-0002": 19451307,
    # Kadın > Üst Giyim > Gömlek
    "LN-0004": 39030338, "LN-0005": 39030338, "MV-0003": 39030338, "LN-0006": 39030338,
    # Kadın > Üst Giyim > Kazak
    "LN-0007": 35390440, "LN-0008": 5618175, "MV-0004": 35537929, "LN-0009": 35537929,
    # Kadın > Üst Giyim > Bluz
    "LN-0010": 35182320, "LN-0011": 35182320, "MV-0005": 35182320, "LN-0012": 35182320,
    # Kadın > Alt Giyim > Pantolon
    "LN-0013": 19995460, "LN-0014": 7205905, "MV-0006": 7205905, "LN-0015": 19995460,
    # Kadın > Alt Giyim > Etek
    "LN-0016": 7391126, "LN-0017": 19451307, "MV-0007": 16431244,
    # Kadın > Dış Giyim > Mont / Ceket
    "KZ-0001": 6532108, "KZ-0002": 6532108, "LN-0018": 6532108, "MV-0008": 6532108,
    "KZ-0003": 7653719, "LN-0019": 7653719, "LN-0020": 7653719, "MV-0009": 7653719,
    # Kadın > Ayakkabı > Spor Ayakkabı / Bot
    "AT-0001": 13450843, "AT-0002": 4901935, "AT-0003": 5560288, "MV-0010": 15398044,
    "KZ-0004": 30156677, "KZ-0005": 36053889, "MV-0011": 30272904, "KZ-0006": 30156679,
    # Erkek > Üst Giyim > Tişört / Gömlek / Kazak
    "RT-0001": 8532616, "RT-0002": 7319172, "RT-0003": 8532616, "MV-0012": 7319172, "RT-0004": 9920820,
    "RT-0005": 8559995, "RT-0006": 11100267, "MV-0013": 5697197, "RT-0007": 10529038,
    "RT-0008": 5710033, "RT-0009": 5710033, "MV-0014": 6691608,
    # Erkek > Alt Giyim > Pantolon / Şort
    "RT-0010": 9464625, "RT-0011": 2897539, "MV-0015": 17082930, "RT-0012": 17082930,
    "RT-0013": None, "MV-0016": None, "RT-0014": None,
    # Erkek > Dış Giyim > Mont
    "KZ-0007": 37607600, "KZ-0008": 19542392, "RT-0015": 35145903, "MV-0017": 19084527,
    # Erkek > Ayakkabı > Spor Ayakkabı
    "AT-0004": 13450843, "AT-0005": 15398044, "AT-0006": 1027130, "MV-0018": 5560288,
    # Aksesuar > Çanta / Şapka
    "NH-0001": 9327162, "NH-0002": 9629915, "NH-0003": 5352628, "MV-0019": None,
    "NH-0004": None, "NH-0005": None, "MV-0020": None,
}

# Nitelik 1 = renk, Nitelik 2 = beden; mağazadaki mevcut alt ürünler gibi Nitelik Grup Id = 0.
NITELIK_1 = "Renk"
NITELIK_2 = "Beden"

# Kategori ve alt ürün başlıkları panelin örnek dosyalarıyla birebir aynı (kategori örneğindeki " Kısa Açıklama"nın
# baştaki boşluğu örnekte de var). Ürün başlıkları "Bilmeniz Gerekenler" listesindeki adlar; Web Servis Kodu örnek
# dosyadan. Kategori Kodları = Ana Kategori Kodu: belge Ana Kategori Kodu için kategorinin "Ted.Kodu"nu, Kategori
# Kodları için "WS kategori kodu"nu istiyor; ürün iki yoldan da bağlanır. Deneme setinde ikisi de çalıştı:
# yeni GK01 ve mevcut T347 (vitrin API'sinde categoryId 352 ve 347).
KATEGORI_BASLIK = [
    "Kategori Kodu", "Kategori Adı", "Üst Kategori Kodu", "Aktif", " Kısa Açıklama", "SEO Ayar", "SEO Başlık",
    "SEO Link", "SEO Anahtar Kelimeler", "SEO Açıklama", "Sıra No", "Filtreleme Paneli", "Ürün Listesi Pasif",
    "Menüde Göster", "Mobilde Göster", "Kategoriyi Göster", "Ürünleri Göster", "Google Ürünler Yolu",
]
URUN_BASLIK = [
    "Web Servis Kodu", "Ürün Adı", "Ana Kategori Kodu", "Kategori Kodları", "Marka", "Stok", "Aktif", "KDV",
    "Fiyat Birimi", "Satış Fiyatı", "KDV Dahil Göster", "İndirim", "Tanıtım Ürünü", "Bayi Ürünü", "Alt Ürün",
    "İlk Resim Linki",
]
ALT_URUN_BASLIK = [
    "Ana Ürün Web Servis Kodu", "Alt Ürün Web Servis Kodu", "Barkod", "Tedarikçi Alt Ürün Kodu",
    "Nitelik 1 Grup Id", "Nitelik 2 Grup Id", "Nitelik 1", "Nitelik 2", "Alış Fiyatı", "Satış Fiyatı",
    "İndirimli Fiyat", "Bayi Satış Fiyatı", "Stok", "Desi", "Ağırlık", "Aktif",
]
FIYAT_GUNCELLEME_BASLIK = ["Web Servis Kodu", "Satış Fiyatı", "KDV"]
KDV_CARPANI = Decimal(100 + KDV_ORANI) / Decimal(100)


def normalize(ad):
    return ad.replace("İ", "i").replace("I", "ı").lower().strip()


def kdv_haric(dahil):
    """KDV dahil fiyat → KDV hariç, 8 ondalık (dışa aktarımdaki gibi: 6665,83333333)."""
    return (Decimal(dahil) / KDV_CARPANI).quantize(Decimal("0.00000001"), rounding=ROUND_HALF_UP)


def sayi(deger):
    """Mağaza dışa aktarımının biçimi: binlik ayracı yok, ondalık virgül, sondaki sıfırlar atılır."""
    metin = format(Decimal(deger).normalize(), "f")
    return metin.replace(".", ",")


def acik_fiyatli(p):
    """Alt ürünlerine açık Satış Fiyatı yazılan ürün (T779 biçimi): indirimli ya da varyanta özel fiyatlı."""
    return p["id"] in INDIRIMLER or any(v.get("price") for v in p["variants"])


def gorsel_url(urun_kodu):
    foto = GORSELLER[urun_kodu]
    return "" if foto is None else PEXELS_URL.format(id=foto)


def csv_oku(yol):
    with open(yol, encoding="utf-8-sig", newline="") as f:
        return list(csv.DictReader(f, delimiter=";"))


def csv_yaz(yol, baslik, satirlar):
    yol.parent.mkdir(parents=True, exist_ok=True)
    with open(yol, "w", encoding="utf-8-sig", newline="") as f:
        w = csv.writer(f, delimiter=";", lineterminator="\r\n", quoting=csv.QUOTE_MINIMAL)
        w.writerow(baslik)
        for satir in satirlar:
            w.writerow([satir.get(b, "") for b in baslik])


class Hata(Exception):
    pass


def kategorileri_esle(katalog_kategorileri, magaza):
    """Katalog kategorilerini tam yol adıyla mağazadakilere eşler; eşleşmeyenlere yeni GK kodu verir."""
    magaza_kod = {s["Kategori Kodu"]: s for s in magaza}
    magaza_yol = {}

    def yol_of(kod):
        parcalar = []
        while kod:
            s = magaza_kod[kod]
            parcalar.insert(0, normalize(s["Kategori Adı"]))
            kod = s["Üst Kategori Kodu"]
        return tuple(parcalar)

    for kod in magaza_kod:
        magaza_yol[yol_of(kod)] = kod

    katalog = OrderedDict((c["id"], c) for c in katalog_kategorileri)

    def katalog_yol(cid):
        parcalar = []
        while cid:
            parcalar.insert(0, normalize(katalog[cid]["name"]))
            cid = katalog[cid]["parent"]
        return tuple(parcalar)

    def katalog_yol_adi(cid):
        parcalar = []
        while cid:
            parcalar.insert(0, katalog[cid]["name"])
            cid = katalog[cid]["parent"]
        return " > ".join(parcalar)

    # Sıra No: aynı üst kategorideki en büyük mevcut sıradan devam.
    sira = {}
    for s in magaza:
        ust = s["Üst Kategori Kodu"]
        sira[ust] = max(sira.get(ust, 0), int(s["Sıra No"] or 0))

    eslesme = OrderedDict()  # katalog id → {kod, yeni, ...}
    mevcut_linkler = {s["SEO Link"] for s in magaza}
    sayac = 0
    bekleyen = list(katalog)
    while bekleyen:  # üst kategori önce gelsin
        ilerledi = False
        for cid in list(bekleyen):
            ust = katalog[cid]["parent"]
            if ust is not None and ust not in eslesme:
                continue
            yol = katalog_yol(cid)
            ust_kod = eslesme[ust]["kod"] if ust is not None else ""
            if yol in magaza_yol:
                eslesme[cid] = {"kod": magaza_yol[yol], "yeni": False, "yol": katalog_yol_adi(cid), "ust_kod": ust_kod}
            else:
                sayac += 1
                kod = "%s%02d" % (YENI_KATEGORI_ONEKI, sayac)
                if kod in magaza_kod:
                    raise Hata("yeni kategori kodu mağazada var: " + kod)
                sira[ust_kod] = sira.get(ust_kod, 0) + 1
                if cid in mevcut_linkler:
                    raise Hata("SEO Link mağazada var: " + cid)
                eslesme[cid] = {
                    "kod": kod, "yeni": True, "yol": katalog_yol_adi(cid), "ust_kod": ust_kod,
                    "ad": katalog[cid]["name"], "link": cid, "sira": sira[ust_kod],
                }
            bekleyen.remove(cid)
            ilerledi = True
        if not ilerledi:
            raise Hata("kategori ağacında döngü ya da eksik üst kategori: " + ", ".join(bekleyen))
    return eslesme


def kategori_satiri(e):
    return {
        "Kategori Kodu": e["kod"], "Kategori Adı": e["ad"], "Üst Kategori Kodu": e["ust_kod"], "Aktif": "1",
        "SEO Ayar": "1", "SEO Başlık": e["ad"], "SEO Link": e["link"], "SEO Açıklama": e["ad"],
        "Sıra No": str(e["sira"]), "Filtreleme Paneli": "1", "Ürün Listesi Pasif": "0", "Menüde Göster": "1",
        "Mobilde Göster": "1", "Kategoriyi Göster": "0", "Ürünleri Göster": "0",
    }


def urun_satiri(p, kategori_kodu):
    stok = sum(int(v["stock"]) for v in p["variants"])
    return {
        "Web Servis Kodu": p["id"], "Ürün Adı": p["name"], "Ana Kategori Kodu": kategori_kodu,
        "Kategori Kodları": kategori_kodu, "Marka": p["brand"], "Stok": str(stok), "Aktif": "1",
        "KDV": str(KDV_ORANI), "Fiyat Birimi": PARA_BIRIMI, "Satış Fiyatı": sayi(kdv_haric(p["price"])),
        "KDV Dahil Göster": "1", "İndirim": "1" if p["id"] in INDIRIMLER else "0",
        "Tanıtım Ürünü": "0", "Bayi Ürünü": "0",  # 777/778 gibi "Satışa Kapalı" olmasın
        "Alt Ürün": "1" if p["variants"] else "0", "İlk Resim Linki": gorsel_url(p["id"]),
    }


def alt_urun_satirlari(p):
    indirim = INDIRIMLER.get(p["id"])
    acik = acik_fiyatli(p)
    satirlar = []
    for v in p["variants"]:
        secenekler = v["options"]
        fazla = set(secenekler) - {NITELIK_1, NITELIK_2}
        if fazla or NITELIK_1 not in secenekler:
            raise Hata("%s: beklenmeyen seçenekler %s" % (v["id"], sorted(secenekler)))
        fiyat = v.get("price") or p["price"]
        if indirim and v.get("price"):
            raise Hata(v["id"] + ": hem varyant fiyatı hem indirim var; indirimli fiyat belirsiz")
        satirlar.append({
            "Ana Ürün Web Servis Kodu": p["id"], "Alt Ürün Web Servis Kodu": v["id"],
            "Tedarikçi Alt Ürün Kodu": v["id"], "Nitelik 1 Grup Id": "0", "Nitelik 2 Grup Id": "0",
            "Nitelik 1": secenekler[NITELIK_1], "Nitelik 2": secenekler.get(NITELIK_2, ""),
            "Alış Fiyatı": "0", "Satış Fiyatı": sayi(kdv_haric(fiyat)) if acik else "0",
            "İndirimli Fiyat": sayi(kdv_haric(indirim)) if indirim else "0",
            "Bayi Satış Fiyatı": "0", "Stok": str(int(v["stock"])), "Desi": "0", "Ağırlık": "0", "Aktif": "1",
        })
    return satirlar


def gorsel_kontrol(url):
    istek = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (katalog-csv kontrol)"})
    with urllib.request.urlopen(istek, timeout=30) as cevap:
        govde = cevap.read()
        return cevap.status, cevap.headers.get("Content-Type", ""), len(govde)


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--katalog", required=True)
    ap.add_argument("--magaza-kategorileri", required=True, help="panelin kategori dışa aktarımı (bütün sütunlar)")
    ap.add_argument("--magaza-alt-urunleri", required=True, help="panelin alt ürün dışa aktarımı (bütün sütunlar)")
    ap.add_argument("--gorselleri-kontrol-et", action="store_true", help="her görsel adresini indirip dener")
    args = ap.parse_args()

    cikti = Path(__file__).resolve().parent.parent / "Claude outputs" / "katalog-csv"
    katalog = json.load(open(args.katalog, encoding="utf-8"))
    magaza_kat = csv_oku(args.magaza_kategorileri)
    magaza_alt = csv_oku(args.magaza_alt_urunleri)

    hatalar = []

    def kontrol(sart, mesaj):
        if not sart:
            hatalar.append(mesaj)

    eslesme = kategorileri_esle(katalog["categories"], magaza_kat)
    yapraklar = {c["id"] for c in katalog["categories"]} - {c["parent"] for c in katalog["categories"] if c["parent"]}

    urunler = katalog["products"]
    deneme_urun = [p for p in urunler if p["id"] in DENEME_URUNLERI]
    kontrol(len(deneme_urun) == len(DENEME_URUNLERI), "deneme ürünü katalogda yok: %s" % DENEME_URUNLERI)

    # Deneme setine girecek yeni kategoriler: deneme ürünlerinin yolundaki yeniler.
    deneme_kat_ids = set()
    for p in deneme_urun:
        cid = p["category"]
        while cid:
            if eslesme[cid]["yeni"]:
                deneme_kat_ids.add(cid)
            cid = next(c["parent"] for c in katalog["categories"] if c["id"] == cid)

    setler = {"deneme": {"kat": [], "urun": [], "alt": []}, "tam": {"kat": [], "urun": [], "alt": []}}
    for cid, e in eslesme.items():
        if e["yeni"]:
            setler["deneme" if cid in deneme_kat_ids else "tam"]["kat"].append(kategori_satiri(e))
    for p in urunler:
        kontrol(p["category"] in yapraklar, p["id"] + ": ana kategori en alt seviye değil")
        hedef = setler["deneme" if p["id"] in DENEME_URUNLERI else "tam"]
        hedef["urun"].append(urun_satiri(p, eslesme[p["category"]]["kod"]))
        hedef["alt"].extend(alt_urun_satirlari(p))

    for ad, s in setler.items():
        csv_yaz(cikti / ad / ("kategoriler-%s.csv" % ad), KATEGORI_BASLIK, s["kat"])
        csv_yaz(cikti / ad / ("urunler-%s.csv" % ad), URUN_BASLIK, s["urun"])
        csv_yaz(cikti / ad / ("alt-urunler-%s.csv" % ad), ALT_URUN_BASLIK, s["alt"])
        csv_yaz(cikti / ad / ("fiyat-guncelleme-%s.csv" % ad), FIYAT_GUNCELLEME_BASLIK, s["urun"])

    markalar = sorted({p["brand"] for p in urunler})

    # ---- Doğrulama ----
    kat_yeni = [e for e in eslesme.values() if e["yeni"]]
    kat_mevcut = [e for e in eslesme.values() if not e["yeni"]]
    varyant_sayisi = sum(len(p["variants"]) for p in urunler)
    kontrol(len(eslesme) == len(katalog["categories"]), "kategori sayısı tutmuyor")
    kontrol(sum(len(s["urun"]) for s in setler.values()) == len(urunler), "ürün sayısı tutmuyor")
    kontrol(sum(len(s["alt"]) for s in setler.values()) == varyant_sayisi, "varyant sayısı tutmuyor")
    kontrol(sum(len(s["kat"]) for s in setler.values()) == len(kat_yeni), "yeni kategori sayısı tutmuyor")

    # Kodlar: benzersiz, mağazadakilerle ve T-Soft'un kendi kod kalıbıyla (T123, TA123) çakışmıyor.
    magaza_kodlari = ({s["Kategori Kodu"] for s in magaza_kat} | {s["Ana Ürün Web Servis Kodu"] for s in magaza_alt}
                      | {s["Alt Ürün Web Servis Kodu"] for s in magaza_alt})
    yeni_kodlar = [e["kod"] for e in kat_yeni] + [p["id"] for p in urunler] + [v["id"] for p in urunler for v in p["variants"]]
    kontrol(len(yeni_kodlar) == len(set(yeni_kodlar)), "yeni kodlar benzersiz değil")
    for kod in yeni_kodlar:
        kontrol(kod not in magaza_kodlari, "kod mağazada var: " + kod)
        kontrol(not re.fullmatch(r"TA?\d+", kod), "kod T-Soft kalıbında: " + kod)
        kontrol(";" not in kod and len(kod) <= 30, "kod biçimi: " + kod)
    linkler = [e["link"] for e in kat_yeni]
    kontrol(len(linkler) == len(set(linkler)), "SEO Link'ler benzersiz değil")

    # Fiyat: ürünlerin ve açık fiyatlı alt ürünlerin Satış / İndirimli Fiyat'ı KDV hariç. O değer T-Soft'ta 8/4/2
    # haneye yuvarlansa ya da 4/2 haneye kesilse ×1,20 sitede katalog fiyatını veriyor mu?
    urun_satiri_of = {s["Web Servis Kodu"]: s for st in setler.values() for s in st["urun"]}
    for p in urunler:
        net = Decimal(urun_satiri_of[p["id"]]["Satış Fiyatı"].replace(",", "."))
        kontrol((net * KDV_CARPANI).quantize(Decimal("0.01"), rounding=ROUND_HALF_UP) == Decimal(p["price"]),
                p["id"] + ": Satış Fiyatı × 1,20 katalog fiyatını vermiyor")
        kontrol("'" not in p["name"] and '"' not in p["name"] and ";" not in p["name"], p["id"] + ": adda tırnak ya da ;")
    yontemler = OrderedDict([("8 hane yuvarlama", (8, ROUND_HALF_UP)), ("4 hane yuvarlama", (4, ROUND_HALF_UP)),
                             ("2 hane yuvarlama", (2, ROUND_HALF_UP)), ("4 hane kesme", (4, ROUND_DOWN)),
                             ("2 hane kesme", (2, ROUND_DOWN))])
    kurus_farki = OrderedDict((y, []) for y in yontemler)
    fiyatlar = [p["price"] for p in urunler]
    for p in urunler:
        if acik_fiyatli(p):
            fiyatlar += sorted({v.get("price") or p["price"] for v in p["variants"]})
            if p["id"] in INDIRIMLER:
                fiyatlar.append(INDIRIMLER[p["id"]])
    fiyatlar = sorted(set(fiyatlar), key=Decimal)
    for dahil in fiyatlar:
        net = kdv_haric(dahil)
        for ad, (hane, kip) in yontemler.items():
            site = (net.quantize(Decimal(1).scaleb(-hane), rounding=kip) * KDV_CARPANI).quantize(Decimal("0.01"), rounding=ROUND_HALF_UP)
            if site != Decimal(dahil):
                kurus_farki[ad].append("%s → %s" % (dahil, site))
    kontrol(not kurus_farki["8 hane yuvarlama"] and not kurus_farki["4 hane yuvarlama"],
            "fiyat geri dönüşü tutmuyor: %s" % (kurus_farki["8 hane yuvarlama"] + kurus_farki["4 hane yuvarlama"]))
    for k, v in INDIRIMLER.items():
        p = next(p for p in urunler if p["id"] == k)
        kontrol(Decimal(v) < Decimal(p["price"]), k + ": indirimli fiyat satış fiyatından küçük değil")

    # Görseller: https; istenirse gerçekten indirilip resim olduğu denenir.
    kontrol(set(GORSELLER) == {p["id"] for p in urunler}, "görsel listesi ürün listesiyle aynı değil")
    adresler = sorted({u for u in (gorsel_url(p["id"]) for p in urunler) if u})
    for u in adresler:
        kontrol(u.startswith("https://") and ";" not in u, "görsel adresi https değil: " + u)
    gorsel_sonuc = []
    if args.gorselleri_kontrol_et:
        for u in adresler:
            try:
                durum, tur, boyut = gorsel_kontrol(u)
                gorsel_sonuc.append((u, durum, tur, boyut))
                kontrol(durum == 200 and tur.startswith("image/"), "görsel açılmadı: %s (%s %s)" % (u, durum, tur))
            except Exception as hata:  # noqa: BLE001 — her hatayı rapora yaz
                kontrol(False, "görsel açılmadı: %s (%s)" % (u, hata))

    # Yazılan dosyalar geri okunur: başlık ve sütun sayısı, alt ürünlerin ana ürünü ürün dosyalarında.
    dosyalar = sorted(cikti.glob("*/*.csv"))
    ana_kodlar = {s["Web Servis Kodu"] for d in dosyalar if d.name.startswith("urunler-") for s in csv_oku(d)}
    for d in dosyalar:
        with open(d, encoding="utf-8-sig", newline="") as f:
            satirlar = list(csv.reader(f, delimiter=";"))
        kontrol(len({len(s) for s in satirlar}) == 1, d.name + ": sütun sayıları farklı")
        if d.name.startswith("alt-urunler-"):
            for s in csv_oku(d):
                kontrol(s["Ana Ürün Web Servis Kodu"] in ana_kodlar, d.name + ": ana ürünü yok " + s["Alt Ürün Web Servis Kodu"])
        if d.name.startswith("urunler-"):
            kontrol(satirlar[0] == URUN_BASLIK, d.name + ": başlık beklenenden farklı")
            for s in csv_oku(d):
                kat_kodlari = {e["kod"] for e in eslesme.values()}
                kontrol(s["Ana Kategori Kodu"] in kat_kodlari, d.name + ": kategori kodu yok " + s["Web Servis Kodu"])
                kontrol(s["Kategori Kodları"] == s["Ana Kategori Kodu"], d.name + ": Kategori Kodları farklı " + s["Web Servis Kodu"])
        if d.name.startswith("fiyat-guncelleme-"):
            kontrol(satirlar[0] == FIYAT_GUNCELLEME_BASLIK, d.name + ": başlık beklenenden farklı")
            urun_dosyasi = d.with_name(d.name.replace("fiyat-guncelleme-", "urunler-"))
            beklenen = [[s["Web Servis Kodu"], s["Satış Fiyatı"], s["KDV"]] for s in csv_oku(urun_dosyasi)]
            kontrol(satirlar[1:] == beklenen, d.name + ": " + urun_dosyasi.name + " ile aynı kod/fiyat/KDV değil")

    # ---- Rapor ----
    print("Kategoriler: %d (mağazada olan %d, yeni %d) · ürün %d · varyant %d · marka %d (%s)" % (
        len(eslesme), len(kat_mevcut), len(kat_yeni), len(urunler), varyant_sayisi, len(markalar), ", ".join(markalar)))
    print("\nKategori eşleşmesi:")
    for e in eslesme.values():
        print("  %-5s %-4s %s%s" % (e["kod"], "YENİ" if e["yeni"] else "", e["yol"],
                                     "  (üst %s, sıra %s, link %s)" % (e["ust_kod"] or "-", e["sira"], e["link"]) if e["yeni"] else ""))
    print("\nDosyalar:")
    for d in dosyalar:
        with open(d, encoding="utf-8-sig", newline="") as f:
            n = sum(1 for _ in f) - 1
        print("  %-36s %4d satır  %6d bayt" % (d.relative_to(cikti), n, d.stat().st_size))
    print("\nİndirimli ürünler (ürün dosyasında İndirim = 1; Satış Fiyatı ürün ve alt üründe, İndirimli Fiyat alt üründe, KDV hariç):")
    for k, v in INDIRIMLER.items():
        p = next(p for p in urunler if p["id"] == k)
        print("  %s %s: %s → %s  (Satış %s, İndirimli %s)" % (k, p["name"], p["price"], v, sayi(kdv_haric(p["price"])), sayi(kdv_haric(v))))
    acik = [p for p in urunler if acik_fiyatli(p)]
    print("\nAlt ürün fiyatı: %d ürün açık fiyatlı (%d alt ürün; T779 biçimi): %s" % (
        len(acik), sum(len(p["variants"]) for p in acik), ", ".join(p["id"] for p in acik)))
    print("  kalan %d ürünün %d alt ürününde Satış Fiyatı 0 (ana ürünün fiyatı; T783 biçimi)" % (
        len(urunler) - len(acik), varyant_sayisi - sum(len(p["variants"]) for p in acik)))
    gorselsiz = [p["id"] for p in urunler if GORSELLER[p["id"]] is None]
    print("\nGörsel: %d ürün görselli (%d farklı adres), %d görselsiz: %s" % (
        len(urunler) - len(gorselsiz), len(adresler), len(gorselsiz), ", ".join(gorselsiz)))
    if gorsel_sonuc:
        boyutlar = [b for _, _, _, b in gorsel_sonuc]
        print("  indirme denemesi: %d/%d adres 200 + image/*; boyut %d-%d kB" % (
            sum(1 for _, d, t, _ in gorsel_sonuc if d == 200 and t.startswith("image/")), len(gorsel_sonuc),
            min(boyutlar) // 1024, max(boyutlar) // 1024))
    print("\nFiyat: %d ürünün Satış Fiyatı × 1,20 = katalog fiyatı (KDV dahil, sitede görünecek)." % len(urunler))
    print("  KDV hariç yazılan %d farklı fiyat (ürün + açık fiyatlı alt ürün + indirimli): T-Soft bu değeri yuvarlar/keserse sitede:" % len(fiyatlar))
    for ad, farklar in kurus_farki.items():
        print("  %-17s %s" % (ad + ":", "hepsi tutuyor" if not farklar else "%d kuruş farkı: %s" % (len(farklar), "; ".join(farklar))))
    print("\nDoğrulama: %s" % ("BAŞARILI" if not hatalar else "%d HATA" % len(hatalar)))
    for h in hatalar:
        print("  - " + h)
    return 0 if not hatalar else 1


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Hata as hata:
        print("HATA: %s" % hata, file=sys.stderr)
        sys.exit(2)
