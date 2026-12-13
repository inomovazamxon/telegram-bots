# Telegram bot namunalari (PHP)

Portfolio saytidagi 6 ta botning ishlaydigan kodi. Hammasi **PHP 8.1+** da yozilgan, tashqi kutubxonasiz
(faqat AI bot Anthropic SDK ishlatadi). Ma'lumotlar har bir botning `data/bot.db` (SQLite) faylida saqlanadi.
Oddiy PHP hostingda ishlaydi — VPS shart emas.

| Papka | Bot | Asosiy imkoniyatlar |
|---|---|---|
| `shop/` | Onlayn do'kon | Katalog, savat, buyurtma, Telegram Payments (Click/Payme), admin buyruqlari, buyurtma holati xabarnomasi |
| `booking/` | Sartaroshxona navbati | Usta/xizmat/kun/vaqt tanlash, band vaqtlar yashiriladi, 1 soat oldin eslatma, Google Sheets (ixtiyoriy) |
| `quiz/` | Test markazi | Fanlar bo'yicha test, har savolga vaqt, reyting, PDF sertifikat |
| `food/` | Kafe buyurtmasi | Menyu, geolokatsiya bo'yicha yetkazish narxi, kuryerlar guruhi, kunlik hisobot |
| `post/` | Kanal boshqaruvi | Rejali postlar, majburiy obuna, guruhda obunasizlar xabarini o'chirish, statistika |
| `ai/` | AI yordamchi | Kompaniya ma'lumotlari asosida javob (Claude), o'zbek/rus tili, operatorga uzatish, suhbat tarixi |

`lib/` — umumiy kod: Telegram API, holatlar, klaviaturalar (`telegram.php`), PDF (`pdf.php`), Google Sheets (`sheets.php`).

## Botni sozlash

1. Telegramda [@BotFather](https://t.me/BotFather) ga `/newbot` yozib, bot yarating va **token** oling.
   Har bir bot uchun alohida token kerak (6 ta bot = 6 ta token).
2. Bot papkasidagi `config.example.php` dan nusxa olib, nomini `config.php` qiling va tokenni yozing.
3. O'z Telegram ID raqamingizni [@userinfobot](https://t.me/userinfobot) dan bilib, `admin_ids` ga yozing.

## Kompyuterda sinash (webhook kerak emas)

```powershell
cd D:\sayt\blog\bots\shop
php bot.php poll
```

Bot ishga tushadi va Telegram'dan xabarlarni o'zi so'rab oladi. To'xtatish: `Ctrl+C`.
Eslatma, rejali post va hisobot kabi vaqtli ishlar ham shu rejimda o'zi bajariladi.

## Hostingga joylash

**Eng oson yo'l — admin panel:** sayt bilan birga yuklangan bo'lsa, admin panel → «🤖 Botlar» bo'limida
tokenni yozib, «Saqlash va ishga tushirish» ni bosing. Webhook o'zi ulanadi, cron havolasi shu yerda ko'rinadi.
Quyidagi qo'lda usul faqat admin panelsiz ishlatish uchun.

1. `bots/` papkasini hostingdagi `public_html/bots/` ga yuklang (ichidagi `.htaccess` bilan birga —
   u `config.php` va bazani brauzerdan yopadi, faqat `bot.php` ochiq qoladi).
2. Har bir botda `config.php` ni to'ldiring.
3. Webhook'ni ulang. Hostingda SSH/terminal bo'lsa:

   ```bash
   cd public_html/bots/shop
   php bot.php setup https://saytingiz.uz/bots/shop/bot.php
   ```

   Buyruq oxirida cron uchun buyruq va havolani chiqarib beradi.
   SSH bo'lmasa, kompyuterda `config.php` bilan shu buyruqni bir marta ishga tushirsangiz ham bo'ladi —
   webhook Telegram tomonida saqlanadi.
4. **Cron** (hosting panelida, har daqiqada) — eslatma, rejali post, test vaqti va hisobotlar uchun.
   `booking`, `quiz`, `food`, `post` botlariga kerak:

   ```
   * * * * * php /home/foydalanuvchi/public_html/bots/booking/bot.php cron
   ```

   yoki panel faqat havola qabul qilsa — `setup` chiqargan `...bot.php?cron=...` havolasini qo'ying.
5. Sayt `https://` bilan ochilishi shart (Telegram webhook faqat HTTPS bilan ishlaydi) —
   hosting panelida bepul SSL'ni yoqing.

Webhook'ni o'chirish: `php bot.php delete`. Xatolar `data/error.log` fayliga yoziladi.

## Botlarga xos sozlamalar

- **shop** — onlayn to'lov uchun BotFather → *Payments* dan Click yoki Payme ni ulang va `payment_token` ga yozing.
  Bo'sh qolsa, faqat naqd to'lov. Mahsulot qo'shish: botda `/add`, statistika: `/admin`.
- **booking** — ustalar, xizmatlar va ish vaqti `bot.php` boshidagi `SERVICES`, `MASTERS`, `WORK_HOURS` da.
  Google Sheets: Google Cloud'da service account yarating, kalit faylini `booking/data/google-credentials.json`
  qilib saqlang, jadvalni service account emailiga "Muharrir" qilib ulashing va `google_sheet_id` ni yozing.
- **quiz** — savollar `questions.php` da. Vaqti tugagan savol cron orqali yopiladi (daqiqada bir marta);
  vaqtidan keyin bosilgan javob esa darhol rad etiladi.
- **food** — menyu `bot.php` boshidagi `MENU` da. Botni kuryerlar guruhiga qo'shing va guruh ID sini `courier_chat_id` ga yozing.
- **post** — botni kanalga **admin** qilib qo'shing. Post rejalash: admin botga istalgan xabar yuboradi va vaqtini tanlaydi.
  Guruhdagi xabarlarni ko'rishi uchun bot guruhda ham admin bo'lishi kerak.
- **ai** — kompaniya ma'lumotlari `knowledge.txt` da. Bir marta `ai` papkasida `composer install` bajaring
  (Anthropic PHP SDK o'rnatiladi; hostingda composer bo'lmasa, `vendor/` papkasini kompyuterdan yuklang).
  Claude API kalitini [console.anthropic.com](https://console.anthropic.com) dan olib, `anthropic_api_key` ga yozing.
  Operator mijoz xabariga *Reply* qilib javob beradi.

## Guruh yoki kanal ID sini bilish

Botni guruhga qo'shing va guruhga biror xabar yozing, keyin `php bot.php poll` ni to'xtatib turgan holda brauzerda oching:
`https://api.telegram.org/bot<TOKEN>/getUpdates` — `"chat":{"id":-100...}` qiymati guruh ID si.
