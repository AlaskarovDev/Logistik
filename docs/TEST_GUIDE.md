# QS Logistics — test bələdçisi

Ünvan: **https://qsl.94-20-57-211.sslip.io** (öz domeniniz bağlananda dəyişəcək).

> Korporativ şəbəkənin Fortinet filtri `sslip.io` domenini bloklayır. Test üçün mobil internet və ya ev
> şəbəkəsindən istifadə edin, ya da sistemə öz domeninizi bağlayaq (DNS `A` qeydi → 94.20.57.211).

## Hesablar

| Rol | Giriş | Nə görür |
|---|---|---|
| Platforma admini | `/platform` — `platform@qsl.local` | Şirkətlər, lisenziya, modullar |
| Şirkət admini | `/app` — `admin@demo.qsl.local` | Hər şey |
| Dispetçer | `dispatcher@demo.qsl.local` | Sifarişlər, planlama, reyslər, izləmə |
| Anbar müdiri | `wms@demo.qsl.local` | WMS |
| Anbardar (mobil) | `picker@demo.qsl.local` | Mobil anbar rejimi |
| Avtopark rəhbəri | `fleet@demo.qsl.local` | Avtopark |
| Sürücülər (mobil) | `driver1@demo.qsl.local` … `driver6@…` | Mobil sürücü rejimi |

Şifrələr ayrıca verilir. Demo istifadəçilərin hamısı eyni şifrəni istifadə edir. İlk girişdən sonra
*Profil → İki faktorlu giriş* ilə 2FA-nı aktivləşdirin. Platforma admini üçün 2FA məcburidir.

Mobil tətbiq: `qs-driver-app` reposundakı APK (`app-release.apk`). Giriş ekranında server ünvanı default olaraq
yuxarıdakı ünvandır.

## Ssenari 1 — Sifarişdən çatdırılmaya (RMS + mobil)

1. **Sifarişlər** səhifəsində sabahkı 60 demo sifarişə baxın. Zona rəngləri müştəri koordinatlarından avtomatik
   təyin olunur.
2. **Planlama lövhəsi**ndə tarixi sabaha qoyun, maşınları seçin və **Hamısını planla** düyməsini basın.
   VROOM yol şəbəkəsi ilə optimallaşdırır və tutumu (kq/m³), mağazaların qəbul saatlarını və sürücü növbəsini
   nəzərə alır. Xəritədə reyslər fərqli rənglərlə görünür.
3. Reysi açın: xəritə, dayanacaqlar, ETA, yük doluluğu. Dayanacaq sırasını dəyişin (↑↓), bir sifarişi reysdən
   çıxarın və **Optimallaşdır** basın.
4. **Çap** → marşrut vərəqi və yükləmə vərəqi (son dayanacaq birinci yüklənir).
5. (WMS ilə) **Yığım vərəqi yarat** → *Anbar → Yığım vərəqləri*. Yığımı vebdən və ya mobil anbar rejimindən edin,
   sonra **Hamısını yüklə**.
6. **Hazırdır** basın. Reys sürücünün tətbiqində görünür.
7. Mobil tətbiqə `driver1` ilə daxil olun. Reys açılır, **Başla** basılır (texniki baxış checklisti çıxır),
   GPS izləmə başlayır.
8. Dayanacaqda bu addımları sınayın:
   - **Çatdım**: müştəriyə 300 m-dən uzaqdırsa sistem rədd edir. Bu radius *Şirkət ayarları*nda dəyişir.
   - **Çatdırıldı**: imza və foto ilə.
   - **Qismən**: sətir üzrə miqdar və səbəb.
   - **Çatdırılmadı**: səbəb ilə.
   - Nağd ödənişi qəbul edin.
   - İnterneti söndürün, bir dayanacaq tamamlayın, sonra interneti yandırın. Əməliyyat təkrarlanmadan sinxronlaşmalıdır.
9. Vebdə **Canlı izləmə**: sürücünün mövqeyi, marşrut izi, gediş faizi. Sifariş səhifəsində çatdırılma sübutu
   (imza, foto, qəbul edən, geofence məsafəsi) görünür.
10. Dayanacağın **İzləmə linki**ni müştəri kimi açın: `/t/...`.
11. **Ödənişlər → Kassa təhvili**: sürücünün topladığı nağd və fərq.
12. Çatdırılmamış sifariş "Planlanmamış" hovuzuna qayıdır. Onu ertəsi günün reysinə yenidən planlayın.

## Ssenari 1a — Manual qruplaşdırma, zona bölgüsü və qrup səhifəsi

Demo-da hər gün sabah üçün 30 sifariş və 6 iadə (S305…) yaranır. Bunlar Bakı (LL) regionuna aiddir, satış
nümayəndəsi kodları 741 / 744 / 2665 / 2667-dir.

1. **Əməliyyatlar → Yeni qrup (manual)**:
   - Region = Bakı, tarix, reys № və default sürücü seçin.
   - Maşın siyahısından 2–3 maşın işarələyin: hər biri üçün tutum kartı açılır (yük maşını şəklində doluluq faizi).
   - Filtrlər: tarix aralığı, tip (Sifariş / İadə), zona, sənəd №, sat. nüm. kodu, ziyarət günü, müştəri, rayon.
   - Sətirləri (və ya işarələnmiş bir neçə sətri) maşın kartının üstünə **sürükləyin**. **Seçilənləri əlavə et**
     aktiv (yaşıl) maşına əlavə edir.
   - Xəritədə nöqtəyə klik nöqtəni seçir. Təyin olunmuş nöqtələr maşının rəngindədir.
   - Sətrə iki dəfə klik sifarişin sətirlərini açır. Karta iki dəfə klik maşının sifarişlərini açır
     (başqa maşına köçürmə və çıxarma).
   - **Qaralama saxla** və ya **Hazır saxla** basın. Hər maşın üçün ayrıca qrup (reys) yaranır, ardıcıllıq
     avtomatik optimallaşdırılır.
2. **Reyslər**:
   - Tablar: Qaralama / Hazır / Çap gözləyir / Çap edilmiş / Göndərilib / Tamamlanıb (sayğaclarla).
   - Axtarışda qrup №, sürücü, maşın, sənəd № (S407…), irsaliyə № (S306…) və sat. nüm. kodu işləyir.
   - Bir neçə reysi işarələyib **Çap et** basın (rut, anbar yükləmə və ya hər ikisi). Çap sayğacı artır.
3. Qrup səhifəsi, **Sifarişlər** tabı:
   - Sənəd və irsaliyə nömrələri, iadə nişanı, qutu və çəki cəmi görünür.
   - **Çıxar** səbəb soruşur, **Silinmişlər** düyməsi jurnalı göstərir.
   - **İxrac** CSV faylı yükləyir. **Sifariş əlavə et** manual qruplaşdırmanı bu qrup üçün açır.
   - **İrsaliyə yenilə** ERP-dən nömrələri çəkir. Bunun üçün Logo connector lazımdır, yoxdursa xəbərdarlıq çıxır.
4. **Dayanacaqlar** tabı:
   - **Sıranı dəyiş (sürüklə)** ilə ardıcıllığı sürükləyib dəyişin. Km və ETA yenidən hesablanır.
   - Sol paneldə yanacaq təxmini və Google Maps / Waze linkləri var. Xəritədə **Tam görünüş** düyməsi var.
5. **Zona bölgüsü**:
   - Azərbaycan xəritəsindən **Bakı** seçin. İnzibati sərhədlər ilk dəfə 1–2 dəqiqəyə yüklənir, sonra keşdən gəlir.
   - **Rayonlar** və ya **Qəsəbə · kənd** səviyyəsində bir neçə ərazi seçin, ya da **Əl ilə çək** ilə sərhədi siçanla
     çəkin.
   - Ad, rəng, günlər, sürücü və maşınları seçib saxlayın. Sahə quruya kəsilir və digər zonalarla kəsişmir.
     Müştərilər zonalara avtomatik bölünür.
6. **Planlama lövhəsi → Zonalar üzrə planla**: hər zonanın sifarişləri həmin zonaya təyin olunmuş maşın və
   sürücülərə paylanır. Demo zonalarında artıq bir maşın və bir sürücü təyin olunub.
7. Mobil tətbiq:
   - **Tarixçə** tabı.
   - Reys ekranında **Marşrutu yenilə**: ardıcıllıq olduğunuz yerdən yenidən qurulur.
   - **Sənəd skan et**: sənəd və ya irsaliyə barkodu dayanacağı açır.
   - Keçilmiş dayanacaqda **Geri qaytar**.
   - İadə sifarişlərində düymə **Götürüldü** adlanır.

## Ssenari 1b — Sürücü nəzarətləri, sənədlər, canlı izləmə

1. **Sürücülər → redaktə → Mobil tətbiq nəzarətləri**: Texniki baxış, GPS izləmə, Geofence yoxlamasını keç,
   Ardıcıllıq, COD.
2. Bir sürücüyə eyni gün üçün iki reys verin:
   - Birinci reysin başlanğıcında texniki baxış soruşulur, sonunda soruşulmur.
   - İkinci reysin başlanğıcında soruşulmur (həmin maşın üçün artıq baxış edilib), sonunda soruşulur.
   - "Texniki baxış" söndürüləndə heç vaxt soruşulmur.
3. Mobil tətbiqdə **Sənədlər**: Satış / Qaytarma tabları, axtarış, skan. **Tənzimlər**: tema, rəqəmli klaviatura,
   şifrə dəyişmə, barmaq izi.
4. **Canlı izləmə**: region, sürücü, status, axtarış və "Yalnız onlayn" filtrləri.
5. Müştəri izləmə linki (`/t/...`): reys yoldadırsa xəritədə ünvan görünür. Kuryerin mövqeyi son 60 dəqiqədə gəlibsə
   o da göstərilir ("N dəq əvvəl"). Səhifə 30 saniyədən bir yenilənir.
6. Formada dəyişiklik edib başqa səhifəyə keçin: panelin öz pəncərəsi çıxır. Brauzerin "Leave site?" pəncərəsi
   heç vaxt çıxmamalıdır.

## Ssenari 2 — Anbar (WMS)

1. *Anbar → Yerlər*: rəflər (A-01-1 …) və **Toplu yarat** generatoru (S-yol ardıcıllığı).
2. *Qəbul*: demo `PO-DEMO-1` sənədini açın və sətirləri qəbul edin. Süd üçün partiya və son istifadə tarixi
   tələb olunur. **Qəbulu bağla** basdıqda yerləşdirmə tapşırıqları yaranır (sistem rəf təklif edir).
3. *Tapşırıqlar*: yerləşdirməni təsdiq edin (başqa rəf seçmək mümkündür).
4. *Stok*: partiya və son istifadə tarixi rənglənir. **Düzəliş**, **Köçür**, **Status dəyiş** (karantin/zədəli).
5. *Sayım*: kor sayım açın, sayın, tamamlayın. Fərqlər jurnala düşür.
6. *Hərəkət jurnalı*: hər dəyişiklik dəyişdirilə bilməz formada yazılır.
7. Yığımda FEFO işləyir: son istifadə tarixi yaxın olan partiya birinci çıxır, vaxtı keçmiş partiya heç vaxt çıxmır.

## Ssenari 3 — Avtopark

Avtopark paneli, yanacaq (norma ilə müqayisə), sənədlər (müddəti bitənlər qırmızıdır), profilaktik təmir
cədvəlləri, iş sifarişləri, texniki baxışlar. Mobil checklistdə nasazlıq qeyd edilsə, avtomatik təmir sifarişi
yaranır.

## Ssenari 4 — İnteqrasiya

1. *API açarları*: açar yaradın. Açar yalnız bir dəfə göstərilir. Scope və IP allowlist təyin edin.
2. API sənədləri: `/docs/api`. `docs/integrations.md`-dəki `curl` nümunəsi ilə sifariş göndərin. Eyni sifarişi
   təkrar göndərin: yenilənir, ikinci nüsxə yaranmır. Planlanmış sifarişi göndərsəniz 409 qayıdır.
3. *Webhook-lar*: [webhook.site](https://webhook.site) ünvanı əlavə edin və **Test göndər** basın. İmza
   başlıqlarına baxın.
4. *Excel idxalı*: şablonu yükləyin, doldurun, əvvəlcə **sınaq rejimi** ilə idxal edin.
5. *ERP bağlantıları*: Logo üçün test MSSQL bazanızın parametrlərini daxil edin, sonra **Bağlantını yoxla** →
   **İndi sinxronlaşdır**. Nəticə *İnteqrasiya jurnalı*nda görünür. 1C üçün OData ünvanı tələb olunur.

## Ssenari 5 — Bildiriş, xərc, GPS, portal, qablaşdırma

1. *İnteqrasiya → Bildiriş kanalları*: SMS və ya WhatsApp kanalı əlavə edin. Mətnlər və gecə rejimi
   *Şirkət ayarları*ndadır, göndərilənlər *Müştəri mesajları*nda görünür.
2. *Tariflər*: tarif yaradın. *Şirkət ayarları*nda yanacaq qiymətini, maşında 1 km xərcini, sürücüdə haqqı yazın.
   Reys səhifəsində və *Xərc və mənfəət* hesabatında nəticəyə baxın.
3. *Planlama lövhəsi*: "Maşına reys" = 2 seçin. Sığmayan sifarişlər həmin maşının ikinci reysinə düşür.
4. *GPS bağlantıları*: Wialon tokeni yazın və ya cihazı `POST /api/v1/telemetry`-yə yönəldin.
5. *Müştəri kartı → Müştəri portalı*: link yaradın, gizli pəncərədə açın, sifariş verin. Linki dəyişin: köhnəsi 404 verir.
6. *Yığım dalğaları → Dalğa yarat*: iki reys seçin, malı bir gedişə yığın.
7. *Yığım vərəqi → Qablaşdır / Etiketlər*: 100×150 mm etiketləri çap edin. Skanerlə hər etiketi oxudun:
   sifariş son etiketlə "yüklənib" olur.

## Ssenari 6 — İdarəetmə və təhlükəsizlik

- *Rollar*: yeni rol yaradın və icazə matrisini işarələyin. Lisenziyada olmayan modullar matrisdə görünmür.
- *İstifadəçilər*: istifadəçini deaktiv edin. Onun açıq sessiyaları və mobil tokenləri dərhal ləğv olunur.
- *Audit jurnalı*: girişlər (uğursuz cəhdlər daxil), dəyişikliklər, IP.
- *Mobil cihazlar*: cihazı bloklayın.
- `/platform` paneli: şirkətin modullarını söndürün (məs. WMS). Menyular və API dərhal bağlanır.

## Məlum məhdudiyyətlər

- Mobil tətbiq yalnız Android üçündür. Hələ real cihazda tam sınaqdan keçməyib.
- Xəritə tile-ları açıq OpenStreetMap serverindəndir. Kommersiya istifadəsi üçün öz tile serverinə keçmək
  tövsiyə olunur.
- SMS, WhatsApp, Wialon və Traccar yalnız saxta (fake) cavablarla yoxlanılıb, real hesabla sınaq lazımdır.
- Etiketdəki SSCC nömrəsi GS1 şirkət prefiksi yazılmayıbsa yalnız şirkət daxilində etibarlıdır.
- Seriya nömrəsi ilə izləmə və e-qaimə hələ yoxdur. Reys xərci paneldən yazılır, sürücü tətbiqindən yox.
- Logo yazma əməliyyatı (irsaliyə/faktura yaratma) hər şirkətin qaydasına görə ayrıca qurulur. Bax
  `docs/integrations.md`.
