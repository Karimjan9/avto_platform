# Avto Platform — production

- Domen: `https://platform.buxoroavto.uz`.
- Server: `169.58.252.161`, Ubuntu 24.04, Nginx, PHP 8.3 FPM, MariaDB.
- Ilova: `/var/www/avto-platform/current` — aktiv release'ga symlink.
- Release'lar: `/var/www/avto-platform/releases/<UTC-release-id>`.
- Doimiy fayllar: `/var/www/avto-platform/shared/.env` va `shared/storage`.
- Linux foydalanuvchisi: `avto_platform`.
- MySQL bazasi: `avto_platform`; foydalanuvchi: `avto_platform_usr@127.0.0.1`.

Production `.env` serverda `0600` huquq bilan saqlanadi. Parollar va `APP_KEY` Git yoki release arxiviga kiritilmaydi. Yangi baza foydalanuvchisi faqat o'z bazasiga kira oladi. `client_demo` CRM bazasi bilan ulanish yo'q.

## Yangi release

Lokal `dev.ps1 build` bilan frontendni yig'ing. Manba va `public/build` fayllarini yangi `.tar.gz` arxivga kiriting. Arxivda `.env`, `.git`, `vendor`, `node_modules`, `storage`, `bootstrap/cache`, `public/hot` va SQLite bazalari bo'lmasin.

Arxivni SSH/SFTP orqali serverga yuklang, so'ng root sifatida:

```bash
bash /var/www/avto-platform/current/deploy/release.sh \
  /root/avto-deploy/platform-new.tar.gz \
  /var/www/avto-platform/current/deploy/site.conf \
  20261018T150000Z
```

Oxirgi argument har release uchun yangi UTC vaqt identifikatori bo'lishi kerak. Skript Composer paketlarini `--no-dev` bilan ilova foydalanuvchisi nomidan o'rnatadi, migratsiya va Laravel keshlarini tayyorlaydi, `current` symlink'ini almashtiradi hamda PHP FPM va faqat shu loyihaning worker'ini yangilaydi. Frontend serverda qayta yig'ilmaydi.

Oldingi release yo'li `/var/www/avto-platform/previous-release` faylida saqlanadi. Kodni qaytarish uchun `current` symlink'ini oldingi release'ga almashtiring, PHP FPM'ni reload qiling va worker'ni restart qiling. Migratsiyalar avtomatik orqaga qaytarilmaydi; baza o'zgarishlarini alohida tekshiring.

## Sotuvchi profili va sharhlar migratsiyasi

Sotuvchi profili/sharhlar relizini mobil mijozdan oldin backendga joylang. Oddiy release skripti yangi `2026_12_02_120000_create_seller_reviews.php` migratsiyasini ham qo'llashi kerak; u faqat `seller_reviews` jadvalini, xaridga bog'liq tashqi kalitlar va har buyurtmaga bitta sharh unique cheklovini yaratadi. Test sharhlari, foydalanuvchilar yoki reytinglar kiritilmaydi. Avvalgi chat relizi hali o'rnatilmagan muhitda `2026_12_01_120000_create_marketplace_conversations.php` ham pending bo'ladi.

Lokal tekshiruv `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` va `FIREBASE_ENABLED=false` bilan `tests/Feature/SellerProfileReviewTest.php` orqali bajariladi; tekshiruv uchun production bazasida migrate/seed ishlatmang. Release'dan keyin `artisan migrate:status`, ochiq faol biznes profili, bo'sh sharh statistikasi va `/me/` yo'llarining tokensiz `401` javobini tekshiring. Haqiqiy xaridor nomidan sharh yaratish tekshiruv qadami emas. Yangi sharhlar yozilgach, kod rollback uchun jadvalni tushirmang: sharh ma'lumotlari va xarid isboti saqlanishi kerak.

## Xizmatlar

- Nginx: `/etc/nginx/sites-available/platform.buxoroavto.uz`.
- PHP pool: `/etc/php/8.3/fpm/pool.d/avto-platform.conf`.
- Queue: Supervisor'dagi `avto-platform-worker`.
- Scheduler: `/etc/cron.d/avto-applications`, har daqiqada ilova foydalanuvchisi nomidan.
- Laravel loglari: `/var/www/avto-platform/shared/storage/logs`.
- Nginx loglari: `/var/log/nginx/avto-platform.*.log`.
- Health endpoint: `https://platform.buxoroavto.uz/up`.
- Platformaga alohida Redis: `avto-platform-redis.service`, faqat `127.0.0.1:6381`, parol bilan. Mavjud umumiy Redis o'zgartirilmaydi. Sessiyalar DB 0, kesh/rate limiter DB 1. AOF yoqilgan; 256 MB `noeviction` chegarasi sessiyalarni kesh tufayli o'chirib yubormaydi. Xotira to'lsa yozuv xatolari bo'lishi mumkin: `used_memory`, `evicted_keys` va loglarni kuzatish zarur. Queue hozir database driver'da.
- PHP pool: ushbu 4 CPU / 8 GB RAM serverda `dynamic`, ko'pi bilan 16 worker, boshlanishda 2 ta. Sekin so'rovlar 5 soniyadan keyin `php-fpm-slow.log` ga yoziladi. Boshqa serverga ko'chirilganda RAM/CPU va worker RSS bo'yicha qayta hisoblanadi.
- `/build/assets/` uchun gzip tayyor fayllar va `public, immutable` / 1 yil kesh. Hashli fayllar `shared/assets` ichida oldingi release'lardan ham saqlanadi, ochiq sahifalar keyingi deploy'dan keyin modullarni topa oladi. Ularni tozalash alohida retention siyosati bilan bajariladi; release vaqtida o'chirilmaydi.
- Kabinet/auth HTML umumiy reverse-proxy/CDN keshiga kiritilmaydi. API qoldiq, bron va shaxsiy javoblari ham umumiy keshga kiritilmaydi.

```bash
supervisorctl status avto-platform-worker
nginx -t
systemctl status php8.3-fpm
systemctl status avto-platform-redis
```

Yangi serverda platformaga xos ishlash sozlamalari root orqali `python3 deploy/configure-performance.py` bilan tayyorlanadi. Oldin PHP 8.3 Redis extension va redis-server o'rnatilgan bo'lsin. Skript `.env` va konfiguratsiyalarni root uchun yopiq zaxiraga saqlaydi, faqat platformaga tegishli pool/vhost va yangi Redis instance'ni sozlaydi; maxfiy parollarni chiqarmaydi. PHP/Nginx konfiguratsiyasi tekshirilib, keyin reload qilinadi. `.env` o'zgarishidan so'ng yangi release'da `artisan optimize` bajarilishi kerak.

Bu sozlamalar cheksiz foydalanuvchi sig'imini kafolatlamaydi. Katta katalogda qidiruvdagi `%LIKE%`, chuqur offset pagination va suratlarning bir nechta o'lchamlarini alohida o'lchash kerak. Haqiqiy ma'lumotlar bilan yuklama profiliga qarab full-text qidiruv, cursor pagination, thumbnail/CDN va qo'shimcha worker/serverlar tanlanadi. Yangi yuklangan rasmlar queue orqali 640 px va 1600 px WebP nusxalarga aylantiriladi: kartochka kichik rasmni, sahifa 1600 px nusxani, zoom esa originalni oladi. Oldingi rasmlarda nusxa bo'lmasa, originalga qaytiladi. Queue va GD extension ishlashi kuzatiladi.

## Web, Android va iOS uchun chat

Uchala mijoz ham `/api/v1/me/conversations` API'si bilan ishlaydi. MariaDB xabarlar va o'qilgan xabar ID'larini saqlaydi. Redis sessiyalar, kesh va so'rov limitlari uchun ishlaydi. Bitta serverda Node.js 20 va ikkita Unix socket yetarli. Bir nechta ilova serveriga o'tilsa, har bir serverdagi ulanishlarga hodisalarni tarqatish ham kerak bo'ladi.

Laravel `GET /api/v1/me/conversations/stream` so'rovini tekshiradi. Nginx faqat ichki yo'l orqali ulanishni Node.js xizmatiga uzatadi. PHP-FPM xabar kutib band bo'lmaydi. SSE oqimi yangilanish borligini bildiradi. Matn va rasmlarni mijoz avtorizatsiyadan o'tib API orqali oladi. Ulanish tiklanganda mijoz oxirgi xabar ID'sidan keyingi xabarlarni so'raydi.

Yangi serverda chat jadvallari va indekslari migratsiyasini bajaring. Quyidagi buyruqlarni tekshirilgan release katalogida root sifatida bajaring. Sinov vaqtinchalik socketlar yaratadi va foydalanuvchi bazasiga yozmaydi.

```bash
runuser -u avto_platform -- /usr/bin/node deploy/chat-relay-check.mjs
install -D -o root -g root -m 0644 deploy/chat-relay.mjs /usr/local/lib/avto-chat/chat-relay.mjs
install -m 0644 deploy/avto-chat.service /etc/systemd/system/avto-chat.service
install -m 0644 deploy/chat-nginx.conf /etc/nginx/snippets/avto-chat.conf
systemctl daemon-reload
systemctl enable --now avto-chat.service
```

Platformaning HTTPS `server` blokiga `include /etc/nginx/snippets/avto-chat.conf;` qatorini bir marta qo'shing. FPM pool'da rasm uchun `upload_max_filesize` kamida 8M, so'rov hajmi chegaralari esa bundan kattaroq bo'lsin. Sozlamalar o'zgarganda tekshiring va qayta yuklang.

```bash
nginx -t && systemctl reload nginx
php-fpm8.3 -t && systemctl reload php8.3-fpm
systemctl is-active avto-chat.service
runuser -u www-data -- test -w /run/avto-chat/stream.sock
runuser -u avto_platform -- test -w /run/avto-chat/publish.sock
```

Tokensiz API so'rovi 401, tashqaridan `/_avto_chat/1` so'rovi 404 qaytarishi kerak. Kabinetda tizimga kirib chatni ochganda oqimda `ready`, yangi xabarda `change` keladi. Oqim uzilsa, mijozlar API orqali davriy tekshirishga o'tadi.

Oddiy PHP release'i alohida o'rnatilgan xizmatni almashtirmaydi. Xizmat kodi yoki unit o'zgarganda avvalgi nusxasini saqlang, yangisini yuqoridagidek o'rnating va `systemctl restart avto-chat.service` bajaring. Xato bo'lsa saqlangan fayllarni tiklang, `systemctl daemon-reload` va restart bajaring. PHP versiyasini qaytarishda xabarlar saqlangan jadvallarni o'chirmang.

## DNS va HTTPS

2026-12-02 (Toshkent vaqti) kuni `platform.buxoroavto.uz` sertifikati yangilandi. `platform` A yozuvi `169.58.252.161` ga yo'naltirilgan; HTTP → HTTPS `301`, `/up` va katalog/e'lonlar API'lari HTTPS orqali `200 OK` qaytardi. Yangi Let's Encrypt sertifikati **2027-03-01 19:06:23 UTC** (Toshkentda **2027-03-02 00:06:23**) gacha amal qiladi. SHA-256 fingerprint: `33:7A:0B:68:43:88:E1:E5:93:1C:83:91:B8:23:D3:BC:00:B3:B9:9C:8B:E0:7E:F7:F5:B9:05:48:71:81:E7:33`.

`/usr/local/sbin/avto-enable-platform-tls` DNS tayyor bo'lgach sertifikatni oldi va HTTPS'ni yoqdi. `avto-platform-tls.timer` muvaffaqiyatdan so'ng avtomatik o'chgan. Yangi serverda yoki DNS qayta tayyorlanganda xizmatni qo'lda ishga tushirish mumkin:

```bash
systemctl start avto-platform-tls.service
journalctl -u avto-platform-tls.service -n 30 --no-pager
```

Keyingi sertifikat yangilanishlarini mavjud `certbot.timer` bajaradi. Nginx reload hook: `/etc/letsencrypt/renewal-hooks/deploy/50-avto-nginx-reload`.

2026-12-02 tekshiruvida `certbot.timer` enabled/active, so'nggi rejalashtirilgan ishlar muvaffaqiyatli edi. Faqat platforma sertifikati uchun `certbot renew --cert-name platform.buxoroavto.uz --dry-run --non-interactive --no-random-sleep-on-renew` sinovi o'tdi; keyin bir marta `--force-renewal` bilan yangilandi. Rejalashtirilgan yangilanishlarda `--force-renewal` ishlatmang. Certbot 2.9.0, webroot `/var/www/letsencrypt`; vhost o'zgartirilmadi. `nginx -t` va sertifikat zanjiri tekshirilib, Nginx reload qilindi. Oldingi lineage (maxfiy kaliti bilan), vhost va reload hook root uchun yopiq `/root/avto-deploy/backups/platform-tls-20261201T200423Z` ichida saqlangan.

Yangilashdan keyin Flutter SDK'dagi Dart `HttpClient` odatiy TLS tekshiruvi bilan `/up`, `/api/v1/catalog`, parts/cars e'lonlari va bitta e'lon tafsilotidan `200` oldi. Mustaqil Python/certifi tekshiruvi ham yangi fingerprint va yaroqli zanjirni tasdiqladi; tokensiz `/api/v1/me` kutilgan `401` qaytardi. Ilovada TLS tekshiruvini chetlab o'tish qo'shilmadi.

Diagnostika: yangilashdan oldingi server sertifikati ham yaroqli edi (2027-01-16 gacha). Ushbu Windows kompyuteridagi Python standart CA to'plami muddati 2025-09-15 da tugagan, X1 tomonidan imzolangan eski ISRG Root X2 oraliq sertifikatini tanlab xato bergan. Certifi bilan va Dart'ning standart tekshiruvida ulanish o'tdi. Bu lokal trust store holati; operatsion tizim sertifikatlari o'zgartirilmadi. Sertifikat sanasi haqidagi xatoni serverdagi haqiqiy expiry bilan solishtiring.

## Zaxiralar

`/usr/local/sbin/avto-backup` har kuni server vaqti bilan 03:15 da ikkala yangi loyihaning bazasi, `.env` va `storage/app` fayllarini `/var/backups/avto` ga saqlaydi. Saqlash muddati 14 kun, papka va fayllar faqat root uchun ochiq. Birinchi zaxira deploy vaqtida olindi. Bu server ichidagi zaxira; boshqa serverga nusxalash sozlanmagan.

Server sozlamalarining dastlabki nusxasi `/root/avto-deploy/backups` ichida. Yangi loyihalarning kirish ma'lumotlari `/root/avto-deployment-credentials.json` ichida `0600` huquq bilan saqlanadi.
