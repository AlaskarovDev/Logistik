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

## RMS sahələri: region, satış nümayəndəsi, irsaliyə, qutu, iadə

Sifariş payload-unda (API, Excel, connector) əlavə sahələr:

| Sahə | Məna |
|---|---|
| `type` | `delivery` (sifariş), `return` (iadə — müştəridən götürülür), `pickup` |
| `region_code` | Region kodu (Logo-da `ORFICHE.DOCTRACKINGNR`). Naməlum kod avtomatik region kimi yaranır. Verilməsə müştərinin regionu götürülür |
| `salesman_code` | Satış nümayəndəsinin kodu (verilməsə müştərinin `salesman_code`-u) |
| `waybill_no` | ERP irsaliyə nömrəsi (S306…) |
| `total_boxes`, `lines[].boxes` | Qutu sayı. Verilməsə məhsulun ən böyük qablaşdırma vahidindən hesablanır |

Müştəridə: `region_code`, `salesman_code`, `delivery_days` (ziyarət günləri, 1–7).

**İrsaliyə nömrələri** qrup (reys) "Hazır" olandan sonra ERP-də yaranır. Onları iki yolla qaytarmaq olar:
- API: `POST /api/v1/orders/waybills` `{"items": [{"order": "<external_id və ya nömrə>", "waybill_no": "S306.000123"}]}`
  → `{"data": {"matched": 1, "missing": []}}` (`orders:write` scope). Sifarişin statusundan asılı olmayaraq yazılır.
- Logo connector: reys səhifəsində **İrsaliyə yenilə** düyməsi `waybills` sorğusunu işlədir
  (`STFICHE TRCODE = 8` + `STLINE.ORDFICHEREF`). Sorğu *Logo — sorğular* bölməsində dəyişdirilə bilər; `{REFS}`
  sifarişlərin `LOGICALREF` siyahısı ilə əvəz olunur.

Hazır reysdən irsaliyəsi olan sifariş çıxarıla bilməz (əvvəl ERP-də irsaliyəni ləğv edin). Çıxarılan hər sifariş
reysin **Silinmişlər** jurnalına yazılır.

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

## Finax

Finax firması Logistic şirkətinə bir kodla qoşulur, ERP bağlantısı və ya API açarı əl ilə yaradılmır.

1. Logistic-də administrator *İnteqrasiya → Finax → Kod yarat* düyməsini basır. Kod 15 dəqiqə keçərlidir və bir dəfə işləyir.
2. Kod Finax-da Logistic qoşulması səhifəsinə yazılır. Finax `POST /api/finax/pair` ilə API açarını və imza sirlərini alır,
   Logistic isə Finax-a baxan webhook yaradır. Yenidən qoşulanda köhnə açar və webhook söndürülür.
3. Finax istifadəçisi `GET /sso/finax?token=…` keçidi ilə şifrəsiz daxil olur. Keçid 60 saniyəlik və birdəfəlikdir.

| Sorğu | Nə edir |
|---|---|
| `GET /api/finax/status` | Şirkət, modullar, rollar, anbarlar |
| `POST /api/finax/users` | İstifadəçilərin **tam** siyahısı. Siyahıda olmayan və ya `active: false` olan SSO hesabı söndürülür. Yeni hesab burada yox, ilk girişdə yaranır |
| `DELETE /api/finax/link` | Əlaqəni bağlayır |

- SSO ilə yaranmış hesabın adını, e-poçtunu və rolunu Finax idarə edir. Əl ilə yaradılmış hesab yalnız bağlanır, dəyişmir.
- Əl ilə yaradılmış administrator hesabına yalnız Finax administratoru daxil ola bilər.
- Logistic-də 2FA tələb olunursa, Finax-da 2FA ilə girməyən istifadəçi adi giriş səhifəsinə yönəldilir.
- Əlaqə bağlananda SSO hesabları silinmir, amma sessiyaları bağlanır.

## Webhook-larda çatdırılma və xərc məlumatı

- `order.*` hadisələrində `delivery` bloku var: reys, sürücü, maşın, izləmə linki, qəbul edən və sübut fayllarının sayı.
  `delivery.at_ms` dəyişikliyin həqiqi vaxtıdır və hər sifariş üçün ciddi artır: daha kiçik olan hadisə köhnədir.
- `trip.dispatched` / `trip.completed`: `km`, `plate`, `at_ms`, `expenses`.
- `trip.expense`: reys xərci, reysə bağlı yanacaq (maşın və vaxta görə avtomatik) və sürücünün reys haqqı; `rid` sabitdir, `deleted` silinmədir.
- `payment.collected`: `rid`, `trip_id` və hər sifarişə düşən `amount`.
- Finax üçün əlavə endpoint-lər `/api/finax/*` altındadır (`routes/finax_data.php`).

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
