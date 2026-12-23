# QS Logistics — layihə konteksti (Claude üçün)

Bu fayl əvvəlki söhbətdə görülən işlərin tam xülasəsidir. Yeni sessiyada buradan davam et.
İstifadəçi ilə **Azərbaycan dilində** danış. İstifadəçi bütün əməliyyatları əvvəlcədən təsdiqləyib
("approve gözləmədən davam et"), işin sonunda özü test etmək istəyir.

## Məhsul və qərarlar (2026-10-21/22)

- Mənbə: `C:\Users\maxsud.hamidli\projects\web\reporting-portal` (Mazarina üçün yazılmış monolit PHP portal:
  sales, audit, merch, RMS/KYP, logistika, anbar; Logo Tiger ERP-yə sıx bağlıdır). Ondan **ayrı satıla bilən**
  yeni məhsul yaradıldı: RMS + logistika + sürücü tətbiqi + WMS + avtopark, **istənilən ERP**-yə inteqrasiya
  (Logo, 1C, digərləri).
- İstifadəçinin seçimləri:
  - Sıfırdan yeni stack. Köhnə portal yalnız biznes məntiqi üçün spesifikasiya rolunu oynayır.
  - Həm SaaS, həm on-prem.
  - İnteqrasiyada əvvəl ERP-dən asılı olmayan API + Excel, sonra Logo/1C.
  - Mobil üçün tam ayrı yeni Flutter layihəsi.
- Stack: Laravel 13 (PHP 8.3), Filament 5 (`/app` = şirkət paneli, `/platform` = vendor paneli), PostgreSQL 16
  (lokal testlər SQLite), Redis, Docker, OSRM + VROOM marşrutlaşdırma.

## Repolar

| Repo | Yer | GitHub |
|---|---|---|
| Backend + veb | `C:\Users\maxsud.hamidli\projects\web\qs-logistics` | `AlaskarovDev/Logistik` (**public**, 2026-12-22-dən; köhnə `MakhsudHamidli/qs-logistics` işlədilmir) |
| Mobil (Flutter) | `C:\Users\maxsud.hamidli\projects\web\qs-driver-app` | `AlaskarovDev/qs-driver-app` (private, 2026-12-22-dən) |

- Git user: AlaskarovDev, e-poçt yalnız GitHub `noreply` ünvanı (repo public-dir, şəxsi ünvan və sirr commit etmə). Commit mesajları Azərbaycanca və bu sətirlə bitir:
  `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- GitHub API tokeni: `printf "protocol=https\nhost=github.com\n\n" | git credential fill` (gh CLI yoxdur).
- **Yeni kompüter (2026-12-20):** repolar `C:\Users\Maqsud\Desktop\MyProj\CronoLogistic\CronoLogistic\` altındadır, yuxarıdakı yollar köhnədir.
- Lokal PHP 8.3: winget `PHP.PHP.NTS.8.3` (`%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.NTS.8.3_*`), composer: `~/.config/herd-lite/bin/composer.phar`.
  Herd-in PHP 8.5-ində `intl` yoxdur, işlətmə. Testləri paralel işlədəndə hər prosesə ayrı `VIEW_COMPILED_PATH` ver.
- Flutter: `C:\src\flutter` (3.47). JDK: Microsoft 17.
- Mobil imza açarı: `C:\Users\Maqsud\.keys\qs-driver\` (2026-12-20-də yenidən yaradılıb, köhnə açar itib; ehtiyat nüsxəsi vacibdir).
  Köhnə açarla imzalanmış tətbiq telefondan silinməlidir, yeniləmə kimi quraşdırılmır.
- **Push (FCM):** Firebase layihəsi `qs-logistics-dc457`. Server `FCM_CREDENTIALS` (xidmət hesabı JSON-u) olmadan push göndərmir.
  Kod: `app/Services/Push`, `app/Jobs/SendPush.php`; mobil: `lib/push`.

## Server və deploy

- VPS `94.20.57.211` (Ubuntu 24.04, 4 CPU, 8 GB). **kadrline layihəsi ilə paylaşılır.** Onun nginx/mariadb/php
  konfiqurasiyasına toxunma.
- SSH alias `qsvps` (`~/.ssh/config`, açar `~/.ssh/qs_logistics_vps`). Tətbiq `/opt/qs-logistics`-də.
  OSRM datası `/opt/qsl-routing/osrm`-də (Azərbaycan).
- URL: https://qsl.94-20-57-211.sslip.io. Host nginx `/etc/nginx/sites-available/qs-logistics` faylındadır,
  Let's Encrypt ilə. Docker portları yalnız `127.0.0.1:8090`-a bağlanır.
- **Giriş şifrələri:** layihədəki `.credentials.local.txt` faylında (gitignore-dadır, commit etmə). Serverdə
  `/root/qs-logistics-credentials.txt`-də.
- **Yeni repoda avtomatik deploy hələ qoşulmayıb** (`VPS_*` sirləri yoxdur): serverdə `scripts/deploy.sh` əl ilə işlədilir.
- **CI/CD (sirlər əlavə olunandan sonra):** `main`-ə push → `.github/workflows/ci.yml`:
  - testlər SQLite və PostgreSQL-də işləyir;
  - keçərsə SSH ilə deploy. Actions açarı serverdə forced-command ilə yalnız `scripts/deploy.sh`-i işlədə bilir.
  - Host açarı `VPS_KNOWN_HOSTS` sirrində pinlənib.
  - `deploy.sh` belə işləyir: git yenilənir → özünü yenidən exec edir → build → DB backup → migrate →
    `permissions:sync` → `qsl:demo --if-empty` → `qsl:sync-seed-credentials` (bir dəfəlik) → **SMOKE testlər**.
- Deploy logunu Actions API ilə oxu (`actions/runs` → `jobs` → `logs`, `SMOKE` sətirlərini grep et).
- **Korporativ şəbəkə (Fortinet)** SSH-i və `*.sslip.io`-nu bloklayır. Server əlçatmazdırsa, Actions logundan istifadə et.
- Backup: cron gecə 02:30 → `/var/backups/qs-logistics` (14 gün saxlanılır).

## Arxitektura qaydaları (pozma)

- **Tenant izolyasiyası:** tenant modelləri `App\Support\Tenancy\BelongsToTenant` istifadə edir. `TenantScope`
  fail-closed-dur (tenant yoxdursa heç bir sətir qaytarmır). `tenant_id` dəyişdirilə bilməz.
  - `users` cədvəli qlobal scope-suzdur, resurslarda əl ilə filtrlənir (`User::ofTenant`).
  - Tenant konteksti `CurrentTenant` ilə qurulur: veb → `ResolveTenant`, API → `AuthenticateApiClient`,
    mobil → `EnsureMobileClient`. Hamısı route binding-dən (`SubstituteBindings`) əvvəl işləyir.
  - Console/job kodu `CurrentTenant::runAs()` istifadə edir.
- **İcazələr:** yalnız `App\Support\Permissions` kataloqunda (`resurs.əməliyyat`), modullara bağlıdır
  (`App\Support\Modules`). Lisenziyada olmayan modulun icazəsi hər zaman rədd edilir. spatie/permission "teams"
  rejimindədir (`tenant_id`). Dəyişiklikdən sonra `php artisan permissions:sync` işlət.
- **Filament resursları** `App\Filament\Support\TenantResource`-dan törəyir (ability → icazə xəritəsi,
  xəritədə olmayan hər şey rədd edilir). Xüsusi `Action`-lar avtomatik avtorizasiya olunmur, onlara
  `->visible(fn () => static::canPermission(...))` əlavə et.
- **ERP kodu** yalnız `app/Integrations`-dadır. Bütün kanallar (API, Excel, connector) eyni yoldan keçir:
  `App\Support\Validation\PayloadRules` + `MasterDataService` / `OrderService`. Uyğunlaşdırma
  `source + external_id` cütü ilə idempotentdir.
- Mobil əməliyyatlar `client_uuid` ilə idempotentdir (oflayn növbə üçün).

## Gotcha-lar (bu layihədə tapılıb)

- **Filament 5:** closure parametrləri ADA görə inject olunur. `fn (Builder $query)`, `$data`, `$state`,
  `$record`, `$get`, `$set` yaz. `fn (Builder $q)` boş Builder alır və "newQueryWithoutRelationships() on null"
  xətası verir.
- **Filament 5:** model policy olmadıqda Filament default olaraq **icazə verir**, ona görə həmişə `TenantResource`
  istifadə et. Xüsusi Tailwind sinifləri kompilyasiya olunmur: Filament komponentləri və inline style işlət.
  `Placeholder` köhnəlib, `TextEntry` istifadə et.
- **`env()`:** `config:cache`-dən sonra kodun içindən `null` qaytarır. Yalnız config fayllarında işlət
  (məs. `config/qsl.php`).
- **`trustHosts`:** Request-də statikdir. Production-u simulyasiya edən testdən sonra
  `Request::setTrustedHosts([])` çağır.
- **PostgreSQL:**
  - sıralama deterministik olmalıdır (`orderBy`);
  - `notifications.data` jsonb-dir;
  - `whereJsonContains` işləyir.
- **Laravel testləri:**
  - mobil token ilə veb sessiya arasında keçəndə `auth()->forgetGuards()` + `shouldUse('web')` çağır;
  - `preventLazyLoading` aktivdir, servislərin giriş nöqtələrində `loadMissing` istifadə et.
- **Logo:** cədvəl adlarında firma 3, period 2 rəqəmlidir (`LG_015_01_ORFICHE`); sütun `LATITUTE` belə yazılır;
  `ITMUNITA`-da əmsal `CONVFACT2/CONVFACT1`-dir.
- **Python heredoc ilə PHP faylı redaktə edəndə** `\\` escape-lərinə diqqət et. Uzun bash heredoc-lar bəzən
  qırılır, faylları Write aləti ilə yaz.

## Görülən iş (fazalar — hamısı tamamlanıb, deploy olunub)

0. **Skelet:**
   - tenancy, RBAC, 2FA (TOTP), audit jurnalı (append-only), təhlükəsizlik başlıqları, rate limit;
   - Docker, CI/CD, backup, nginx + SSL.
1. **Kanonik model və inteqrasiya:**
   - anbarlar, zonalar, müştərilər, məhsullar və vahidləri, səbəb kodları;
   - sifarişlər: status maşını, plana düşmüş sifarişin ERP üzərindən dəyişdirilməsinə 409;
   - `/api/v1`: API açarı (sha256, scope, IP allowlist), idempotency, batch, OpenAPI `/docs/api`;
   - webhook-lar (HMAC imza, backoff, SSRF qoruması), Excel/CSV idxalı.
2. **RMS:**
   - planlama lövhəsi: VROOM (tutum, vaxt pəncərəsi, növbə), ehtiyat evristik;
   - reyslər, zonalar (poliqon redaktoru), canlı izləmə, çap (marşrut + LIFO yükləmə vərəqi);
   - sürücülər (mobil hesab), maşınlar.
3. **Mobil API və sürücü funksiyaları:**
   - cihaz tokeni, geofence, ardıcıllıq, tam/qismən/çatdırılmadı;
   - imza və foto ilə çatdırılma sübutu, ödəniş və kassa təhvili, GPS, mobil cihazların bloklanması.
4. **Avtopark:** yanacaq (tam bak metodu, normaya qarşı), sənədlər, təmir planları, iş sifarişləri,
   texniki yoxlama (DVIR) → avtomatik iş sifarişi, `fleet:alerts`.
5. **WMS:**
   - yerlər (generator, S-yol), partiyalar və son istifadə tarixi, dəyişdirilməz stok jurnalı;
   - qəbul/ASN (tolerans), yerləşdirmə;
   - reysə görə yığım (FEFO, çatışmazlıq), rampada yükləmə, sayım, min/max doldurma;
   - anbardar mobil API, `/api/v1/stock`, `/api/v1/receipts`.
6. **ERP:**
   - `erp_connections` (şifrələnmiş), Logo MSSQL (dəyişdirilə bilən SELECT-lər, geri yazma), 1C OData;
   - `erp:sync-due`, `docs/integrations.md`, `docs/1c/QSLogistics_HTTPService.bsl`.
- **Əlavə:** dashboard vidjetləri, RMS hesabatları (Excel), müştəri izləmə linki `/t/{token}`, şirkət
  ayarları, `qsl:demo` (Bakı demo datası), saat qurşağı Asia/Baku.
- **Təhlükəsizlik auditi:** H1 (rol eskalasiyası), H2 (Host header) və bütün orta tapıntılar düzəldilib,
  reqressiya testləri `tests/Feature/Core/SecurityRegressionTest.php`-dədir.
  - Qəsdən açıq saxlanılanlar: API sənədləri hamıya açıqdır; cihaz bloku client `device_id`-yə bağlıdır.
- **RMS köçürməsi (2026-10-22, köhnə portalın KYP/"Qrup" funksiyaları):** reys = köhnə "qrup".
  - Regionlar (`regions`, `region_user` default region); sifarişdə `waybill_no`, `salesman_code`, `total_boxes`, `type=return` (iadə);
    `POST /api/v1/orders/waybills`; Logo connector `waybills` sorğusu (`ProvidesWaybills`).
  - `GroupBuilder` səhifəsi (manual qruplaşdırma: maşın kartları, sürüklə-burax, xəritə; hər maşına bir reys), JS `public/js/qsl-group-builder.js`.
  - Reys siyahısı: status/çap tabları, geniş axtarış, toplu çap (`trips.print-batch`, `print_count`); reys səhifəsi: `OrdersRelationManager`
    (silinmişlər `trip_removed_orders`, ixrac, irsaliyə yenilə), dayanacaqların drag reorder-i.
  - `ZoneDivision` sihirbazı (JS `public/js/qsl-zone-wizard.js`, geo faylları `public/vendor/geo`, `polygon-clipping`); şəhər vahidləri
    Overpass-dan `FetchCityUnits` job ilə, keş `storage/app/geo` (30 gün). Zonaya sürücü/maşın (`zone_driver`, `zone_vehicle`) →
    `PlanningService::autoPlanByZones`. CARTO tile-ları API açarı tələb edir — yalnız OSM tile işlət.
  - Mobil: `driver/trips?from&to`, `stops/{id}/unskip`, `trips/{id}/reoptimize`, `driver/lookup?code=`.
  - `qsl:demo` hər deploy-da idempotent `enrich()` edir (sabah üçün sifariş + iadə).
- **2026-12-23 (`feature/roadmap` budağı):**
  - Planlama: tutum/palet/soyuducu, bir maşına bir neçə reys (`reys_no`), fasilə, hazırlıq yoxlaması (`readinessIssues`),
    ən dolu an `trips.peak_weight_kg` (qaytarma boşalan yerə yüklənir), qaytarılan malın anbara qəbulu (`ReturnsService`).
  - Backup: `scripts/backup.sh` + `BACKUP_REMOTE` (kənar nüsxə, rsync/SSH).
  - Müştəri mesajları: `app/Services/Messaging`, `MessagingChannel` (şifrəli), `messages` icazəsi.
  - Xərc/tarif: `app/Services/Costs`, `Tariff`, `TripExpense`, `CostReport`, `costs` icazəsi.
  - GPS: `app/Services/Telematics`, `gps:poll` (hər dəqiqə), `POST /api/v1/telemetry`, `TrackerConnection` (şifrəli).
  - Portal: `/p/{token}` (`CustomerPortal`); token şifrəli + sha256 ilə axtarılır, audit jurnalına yazılmır.
  - WMS: `WaveService` (dalğa), `PackingService` (SSCC), `Code128` (SVG), etiket `/packages/labels`.
  - Sirləri `tenant.settings`-ə yazma (düz JSON-dur): şifrəli modeldən istifadə et. `Queue::before` `sync`-i ötürür.
  - Eloquent `Collection::merge` id-yə görə birləşdirir: `toBase()` işlət.
- **Testlər:** backend 213, Flutter 127, hamısı keçir. phpunit `memory_limit=512M`. Mobil tətbiq 1.2.0+3.
- **Gotcha:** Bash-də `cmd | tail && git commit` testin xətasını gizlədir — exit code-u ayrıca yoxla. Uzun bash heredoc-lar
  bu mühitdə qırılır: Python redaktə skriptlərini Write ilə fayla yaz. Sync queue job-dan sonra testdə `actingAs` yenidən çağır.
- **Mobil tətbiq (`qs-driver-app`):**
  - sürücü rejimi və anbar (skaner) rejimi, oflayn outbox, foreground GPS, POD, texniki yoxlama, yanacaq,
    2FA ilə giriş;
  - APK: `build\app\outputs\flutter-apk\` (universal + split-per-abi).

## Sənədlər

- `README.md` — modullar və arxitektura
- `docs/TEST_GUIDE.md` — test ssenariləri (AZ)
- `docs/integrations.md`, `docs/mobile-api.md`, `docs/1c/`

## Qalan işlər / növbəti addımlar

- İstifadəçinin test nəticələrinə görə düzəlişlər (son addım: istifadəçiyə test etməsi deyildi).
- Real cihazda mobil QA: Android 14 arxa plan lokasiyası, Xiaomi/Samsung batareya rejimi. iOS yoxdur.
- Real Logo/1C bazasında connector testi. Logo-da irsaliyə/faktura yaratma hər müştəriyə görə qurulur
  (`QS_Auto_BillingQueue` və ya Logo Objects).
- Öz xəritə tile serveri, öz domen (`APP_URL`-i dəyiş + certbot).
- P1 funksiyalar:
  - seriya nömrəsi ilə izləmə, sürücü tətbiqində reys xərci;
  - SMS/WhatsApp/Wialon-un real hesabla sınağı;
  - e-qaimə (e-taxes.gov.az) istinadı.
