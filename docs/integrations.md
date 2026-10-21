# ERP inteqrasiyası

QS Logistics hər ERP ilə üç yoldan biri ilə işləyir. Üçü də eyni validasiya və idempotentlik qaydalarından keçir
(`source + external_id` cütü; eyni sənədi təkrar göndərmək təhlükəsizdir).

| Yol | Nə vaxt | Harada qurulur |
|---|---|---|
| **REST API + webhook** | İstənilən ERP; ERP tərəfində proqramçı var | *İnteqrasiya → API açarları*, *Webhook-lar*; sənəd: `/docs/api` |
| **Daxili connector** (Logo MSSQL, 1C OData) | ERP-yə şəbəkədən çatmaq mümkündür (on-prem quraşdırma və ya VPN) | *İnteqrasiya → ERP bağlantıları* |
| **Excel / CSV** | Kiçik müştərilər, ilkin yükləmə | *İnteqrasiya → Excel idxalı* (şablonlar orada) |

Məlumat axını:

```
ERP ──(sifariş, müştəri, məhsul, ASN)──► QS Logistics ──(status, çatdırılma, ödəniş, qəbul nəticəsi)──► ERP
       API / connector / Excel                               webhook / connector geri yazma
```

## Logo Tiger / Go / Enterprise (MSSQL connector)

1. *İnteqrasiya → ERP bağlantıları → Yarat*, ERP = **Logo**.
2. Server, port (1433), baza, istifadəçi (yalnız SELECT icazəsi kifayətdir, geri yazma lazımdırsa — müvafiq cədvəldə UPDATE),
   firma və dövr nömrəsi. Cədvəl adları avtomatik `LG_015_01_ORFICHE` formatında qurulur.
3. **Anbar xəritəsi:** Logo anbar nömrəsi (`SOURCEINDEX`) → QS Logistics anbar kodu.
4. Standart sorğular Logo standart sxemi üzrədir: müştərilər `CLCARD`, məhsullar `ITEMS` + `ITMUNITA` + `UNITSETL` + `UNITBARCODE`,
   sifarişlər — təsdiqlənmiş (`STATUS = 4`), ləğv edilməmiş satış sifarişləri (`ORFICHE TRCODE = 1` + `ORFLINE`).
   Şirkətinizdə fərqli qayda varsa (məs. özəl kod, başqa status) — *Logo — sorğular* bölməsində sorğunu dəyişin.
   Sütunlar kanonik adlarla adlandırılmalıdır (`code`, `name`, `sku`, `quantity`, `_cursor` ...). Oxuma sorğuları
   yalnız tək `SELECT` ola bilər.
5. **Geri yazma** (istəyə görə): məsələn çatdırılma statusunu sifarişin bir sahəsinə yazmaq:
   ```sql
   UPDATE LG_{FIRM}_{PERIOD}_ORFICHE SET GENEXP4 = :status WHERE LOGICALREF = :external_id
   ```
   İrsaliyə/faktura yaratmaq üçün tövsiyə olunan yol — Logo Objects / REST servisi və ya mövcud
   `QS_Auto_BillingQueue` kimi növbə cədvəlinə `INSERT` (Logo servis tərəfi onu emal edir).
6. *Bağlantını yoxla* → *İndi sinxronlaşdır*. Nəticələr *İnteqrasiya jurnalı*nda görünür. Sonrakı sinxronlar yalnız
   dəyişən qeydləri oxuyur (`CAPIBLOCK_MODIFIEDDATE` kursoru); *Tam yenidən çək* kursoru sıfırlayır.

SaaS rejimində MSSQL serveri internetdə deyilsə, VPN qurun və ya API yolundan istifadə edin. Daxili şəbəkə
ünvanlarına (10.x, 192.168.x ...) qoşulma təhlükəsizlik səbəbi ilə SaaS-da bağlıdır; on-prem quraşdırmada
`QSL_ALLOW_PRIVATE_WEBHOOKS=true` ilə açılır.

## 1C:Enterprise (OData connector + HTTP servis)

**Oxuma (1C → QS Logistics):**
1. 1C-də standart OData interfeysini aktivləşdirin (*Администрирование → Интеграция → Стандартный интерфейс OData*)
   və `Catalog_Контрагенты`, `Catalog_Номенклатура`, `Document_ЗаказКлиента` obyektlərini yayımlayın.
2. *ERP bağlantıları → Yarat*, ERP = **1C**, OData ünvanı: `https://<server>/<baza>/odata/standard.odata`.
3. Standart sahə xəritəsi *1C:Управление торговлей 11 / ERP 2* üçündür. Konfiqurasiyanız fərqlidirsə "Sahə xəritəsi
   (JSON)" ilə entity və sahə adlarını dəyişin (məs. `"orders": {"entity": "Document_ЗаказПокупателя"}`).
4. Anbar xəritəsi: `Склад_Key` (GUID) → anbar kodu.

**Yazma (QS Logistics → 1C):** 1C-də HTTP servis yaradın və *İnteqrasiya → Webhook-lar*da onu hadisələrə abunə edin
(`order.delivered`, `order.failed`, `payment.collected`, `receipt.completed`). Nümunə modul:
[`docs/1c/QSLogistics_HTTPService.bsl`](1c/QSLogistics_HTTPService.bsl). Modul imzanı (`X-QSL-Signature`) yoxlayır
və hadisəni növbəti emal üçün qeyd edir (orada sifarişin statusunu, satış sənədini və ya kassa mədaxilini yaratmaq
şirkətin qaydalarına görə tamamlanır).

## Webhook imzasının yoxlanması

```
X-QSL-Signature: t=1761123456,v1=5d1c...e9
imza = hex( HMAC_SHA256( secret, t + "." + raw_body ) )
```
`t` 5 dəqiqədən köhnədirsə rədd edin. Eyni `X-QSL-Delivery` ID ilə təkrar gələn hadisəni bir dəfə emal edin.

## API nümunəsi (curl)

```bash
curl -X POST https://<host>/api/v1/orders \
  -H "Authorization: Bearer qsl_xxxxxxxxxx_..." -H "Idempotency-Key: ORF-1001-v1" \
  -H "Content-Type: application/json" -d '{
    "external_id": "ORF-1001",
    "customer": {"code": "120.01", "name": "Bravo #1", "lat": 40.41, "lng": 49.86},
    "warehouse_code": "MAIN", "delivery_date": "2026-10-23", "payment_method": "cash",
    "lines": [{"sku": "SU05", "quantity": 2, "unit": "QUTU", "unit_price": 5.4}]
  }'
```
