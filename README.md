# Telegram bot namunalari — Python versiyasi

> **© 2026 Azamxon Inomov ([github.com/inomovazamxon](https://github.com/inomovazamxon)). Barcha huquqlar himoyalangan.**
> Bu kod faqat ko'rish uchun ochiq: nusxalash, ishlatish, o'zgartirish va tarqatish muallifning yozma ruxsatisiz
> taqiqlanadi. To'liq shartlar — [LICENSE](../LICENSE). *All rights reserved, view only — see [LICENSE](../LICENSE).*

Portfolio saytidagi 6 ta botning **Python + aiogram 3** dagi versiyasi. Xuddi shu botlarning PHP versiyasi —
repozitoriyning asosiy papkasida (`../shop`, `../booking` …). Bu versiyada ham ma'lumotlar **SQLite** faylida saqlanadi (alohida server bazasi shart emas).

| Papka (`python/` ichida) | Bot | Asosiy imkoniyatlar |
|---|---|---|
| `shop/` | Onlayn do'kon | Katalog, savat, buyurtma, Telegram Payments (Click/Payme), admin panel, buyurtma holati xabarnomasi |
| `booking/` | Sartaroshxona navbati | Usta/xizmat/kun/vaqt tanlash, band vaqtlar yashiriladi, 1 soat oldin eslatma, Google Sheets (ixtiyoriy) |
| `quiz/` | Test markazi | Fanlar bo'yicha test, har savolga 30 soniya, reyting, PDF sertifikat |
| `food/` | Kafe buyurtmasi | Menyu, geolokatsiya bo'yicha yetkazish narxi, kuryerlar guruhi, kunlik hisobot |
| `post/` | Kanal boshqaruvi | Rejali postlar, majburiy obuna, guruhda obunasizlar xabarini o'chirish, statistika |
| `ai/` | AI yordamchi | Kompaniya ma'lumotlari asosida javob (Claude), o'zbek/rus tili, operatorga uzatish, suhbat tarixi |

## O'rnatish (bir marta)

Python 3.10 yoki yangisi kerak.

```powershell
cd python
python -m venv .venv
.venv\Scripts\activate
pip install -r requirements.txt
```

## Botni ishga tushirish

1. Telegramda [@BotFather](https://t.me/BotFather) ga `/newbot` yozib, yangi bot yarating va **token** oling.
2. Bot papkasidagi `.env.example` faylidan nusxa olib, nomini `.env` qiling va ichiga tokenni yozing.
3. O'z Telegram ID raqamingizni [@userinfobot](https://t.me/userinfobot) dan bilib, `ADMIN_IDS` ga yozing.
4. Ishga tushiring:

```powershell
python shop\bot.py
```

Har bir bot uchun alohida token kerak (6 ta bot = 6 ta token).

## Botlarga xos sozlamalar

- **shop** — onlayn to'lov uchun BotFather → *Payments* bo'limidan Click yoki Payme ni ulang va `PAYMENT_TOKEN` ga yozing. Bo'sh qolsa, faqat naqd to'lov ishlaydi. Mahsulot qo'shish: botda `/add`.
- **booking** — ustalar, xizmatlar va ish vaqti `bot.py` boshidagi `MASTERS`, `SERVICES`, `WORK_HOURS` da. Google Sheets kerak bo'lsa: Google Cloud'da service account yarating, kalit faylini `booking/google-credentials.json` qilib saqlang, jadvalni service account emailiga ulashing va `GOOGLE_SHEET_ID` ni yozing.
- **quiz** — savollar `questions.py` faylida. 70% va undan yuqori natijaga sertifikat beriladi.
- **food** — menyu `bot.py` boshidagi `MENU` da. Kafe koordinatalari, yetkazish narxi va kuryerlar guruhi ID si `.env` da. Botni kuryerlar guruhiga qo'shing.
- **post** — botni kanalga **admin** qilib qo'shing. Post rejalash: admin botga istalgan xabar (matn, rasm, video) yuboradi va vaqtini tanlaydi.
- **ai** — kompaniya haqidagi ma'lumotlar `knowledge.txt` da, bot faqat shunga tayanib javob beradi. Claude API uchun kompyuterda `ant auth login` qiling yoki `.env` ga `ANTHROPIC_API_KEY` yozing ([console.anthropic.com](https://console.anthropic.com)). Operator guruhi ID sini `OPERATOR_CHAT_ID` ga yozing; operator foydalanuvchi xabariga *Reply* qilib javob beradi.

## Serverga joylash

Python bot doim ishlashi uchun doimiy ishlaydigan server (VPS) kerak — oddiy PHP hosting yetmaydi:

```bash
pip install -r requirements.txt
nohup python shop/bot.py &
```

yoki `systemd` / `pm2` / Docker orqali.

## Guruh yoki kanal ID sini bilish

Botni guruhga qo'shing va guruhga biror xabar yozing, keyin brauzerda oching:
`https://api.telegram.org/bot<TOKEN>/getUpdates` — `"chat":{"id":-100...}` qiymati guruh ID si.
