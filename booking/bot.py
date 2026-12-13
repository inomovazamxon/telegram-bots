# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
Booking Bot — sartaroshxona uchun onlayn navbat.

Imkoniyatlar:
  • Xizmat -> usta -> kun -> bo'sh vaqt tanlash (band vaqtlar ko'rinmaydi)
  • Telefon raqami bir marta so'raladi
  • Navbatdan 1 soat oldin avtomatik eslatma
  • "Mening navbatlarim" va bekor qilish
  • Admin: har bir yangi navbat haqida xabar, /today — bugungi jadval
  • Ixtiyoriy: har bir navbat Google Sheets jadvaliga yoziladi
"""
import asyncio
import logging
import os
import sqlite3
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

from aiogram import Bot, Dispatcher, F, Router
from aiogram.client.default import DefaultBotProperties
from aiogram.enums import ParseMode
from aiogram.filters import Command, CommandStart
from aiogram.filters.callback_data import CallbackData
from aiogram.fsm.context import FSMContext
from aiogram.fsm.state import State, StatesGroup
from aiogram.types import CallbackQuery, Message
from aiogram.utils.keyboard import InlineKeyboardBuilder, ReplyKeyboardBuilder
from dotenv import load_dotenv

BASE = Path(__file__).parent
load_dotenv(BASE / ".env")

BOT_TOKEN = os.getenv("BOT_TOKEN", "")
ADMIN_IDS = {int(x) for x in os.getenv("ADMIN_IDS", "").replace(" ", "").split(",") if x}
SALON_NAME = os.getenv("SALON_NAME", "Barber Style")
SALON_ADDRESS = os.getenv("SALON_ADDRESS", "Toshkent")
GOOGLE_SHEET_ID = os.getenv("GOOGLE_SHEET_ID", "").strip()
TZ = ZoneInfo("Asia/Tashkent")

# ───────────── Salon sozlamalari — o'zingizga moslang ─────────────
SERVICES = {
    "haircut": ("✂️ Soch olish", 60, 80_000),     # nomi, daqiqa, narx
    "beard": ("🧔 Soqol", 30, 40_000),
    "combo": ("💆 Kompleks", 90, 110_000),
}
MASTERS = {
    "jasur": "Jasur",
    "bekzod": "Bekzod",
    "sardor": "Sardor",
}
WORK_HOURS = (10, 20)      # 10:00 dan 20:00 gacha
SLOT_MINUTES = 30          # vaqtlar har 30 daqiqada
DAYS_AHEAD = 7
DAY_OFF = {6}              # 6 = yakshanba
WEEKDAYS = ["Du", "Se", "Ch", "Pa", "Ju", "Sh", "Ya"]

# ───────────────────────── Baza ─────────────────────────
db = sqlite3.connect(BASE / "booking.db")
db.row_factory = sqlite3.Row
db.executescript("""
CREATE TABLE IF NOT EXISTS clients (user_id INTEGER PRIMARY KEY, name TEXT, phone TEXT);
CREATE TABLE IF NOT EXISTS bookings (
    id INTEGER PRIMARY KEY, user_id INTEGER, service TEXT, master TEXT,
    start TEXT, end TEXT, status TEXT DEFAULT 'active', reminded INTEGER DEFAULT 0
);
""")


def now() -> datetime:
    """Toshkent vaqti (bazada vaqt zonasisiz saqlanadi)."""
    return datetime.now(TZ).replace(tzinfo=None)


def money(n: int) -> str:
    return f"{n:,}".replace(",", " ") + " so'm"


def free_slots(master: str, day: datetime, duration: int) -> list[datetime]:
    """Ustaning shu kundagi bo'sh vaqtlari."""
    busy = [
        (datetime.fromisoformat(b["start"]), datetime.fromisoformat(b["end"]))
        for b in db.execute(
            "SELECT start, end FROM bookings WHERE master = ? AND status = 'active' AND start LIKE ?",
            (master, day.date().isoformat() + "%"),
        )
    ]
    slots = []
    t = day.replace(hour=WORK_HOURS[0], minute=0, second=0, microsecond=0)
    close = day.replace(hour=WORK_HOURS[1], minute=0, second=0, microsecond=0)
    while t + timedelta(minutes=duration) <= close:
        end = t + timedelta(minutes=duration)
        overlaps = any(t < b_end and end > b_start for b_start, b_end in busy)
        if t > now() + timedelta(minutes=30) and not overlaps:
            slots.append(t)
        t += timedelta(minutes=SLOT_MINUTES)
    return slots


# ───────────────────────── Google Sheets (ixtiyoriy) ─────────────────────────
def _sheet_append(row: list):
    import gspread  # faqat kerak bo'lganda yuklanadi
    gc = gspread.service_account(filename=str(BASE / "google-credentials.json"))
    gc.open_by_key(GOOGLE_SHEET_ID).sheet1.append_row(row)


async def sync_to_sheet(row: list):
    if not GOOGLE_SHEET_ID or not (BASE / "google-credentials.json").exists():
        return
    try:
        await asyncio.to_thread(_sheet_append, row)
    except Exception as e:  # jadval xatosi botni to'xtatmasin
        logging.warning("Google Sheets xatosi: %s", e)


# ───────────────────────── Callback'lar ─────────────────────────
class SrvCb(CallbackData, prefix="srv"):
    key: str


class MstCb(CallbackData, prefix="mst"):
    key: str


class DayCb(CallbackData, prefix="day"):
    date: str            # 2026-12-14


class TimeCb(CallbackData, prefix="tm"):
    hhmm: str            # 1530


class CancelCb(CallbackData, prefix="cnl"):
    id: int


class Book(StatesGroup):
    phone = State()


def main_menu():
    kb = ReplyKeyboardBuilder()
    for t in ["📅 Navbat olish", "🗒 Mening navbatlarim", "💈 Xizmatlar va narxlar", "📍 Manzil"]:
        kb.button(text=t)
    kb.adjust(2)
    return kb.as_markup(resize_keyboard=True)


router = Router()


@router.message(CommandStart())
async def start(message: Message, state: FSMContext):
    await state.clear()
    await message.answer(
        f"Assalomu alaykum! 💈 <b>{SALON_NAME}</b> ga xush kelibsiz.\n"
        "Navbatga yozilish uchun «📅 Navbat olish» ni bosing.",
        reply_markup=main_menu(),
    )


@router.message(F.text == "💈 Xizmatlar va narxlar")
async def prices(message: Message):
    lines = [f"{name} — {money(price)} ({mins} daqiqa)" for name, mins, price in SERVICES.values()]
    await message.answer("💈 <b>Xizmatlar</b>\n\n" + "\n".join(lines))


@router.message(F.text == "📍 Manzil")
async def address(message: Message):
    await message.answer(f"📍 {SALON_ADDRESS}\n🕙 Ish vaqti: {WORK_HOURS[0]}:00 – {WORK_HOURS[1]}:00 (yakshanba dam)")


@router.message(F.text == "📅 Navbat olish")
async def choose_service(message: Message, state: FSMContext):
    await state.clear()
    kb = InlineKeyboardBuilder()
    for key, (name, mins, price) in SERVICES.items():
        kb.button(text=f"{name} · {money(price)}", callback_data=SrvCb(key=key))
    kb.adjust(1)
    await message.answer("Xizmatni tanlang:", reply_markup=kb.as_markup())


@router.callback_query(SrvCb.filter())
async def choose_master(call: CallbackQuery, callback_data: SrvCb, state: FSMContext):
    await state.update_data(service=callback_data.key)
    kb = InlineKeyboardBuilder()
    for key, name in MASTERS.items():
        kb.button(text=f"👤 {name}", callback_data=MstCb(key=key))
    kb.adjust(3)
    await call.message.edit_text("Ustani tanlang:", reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(MstCb.filter())
async def choose_day(call: CallbackQuery, callback_data: MstCb, state: FSMContext):
    await state.update_data(master=callback_data.key)
    data = await state.get_data()
    duration = SERVICES[data["service"]][1]
    kb = InlineKeyboardBuilder()
    today = now()
    for i in range(DAYS_AHEAD):
        d = today + timedelta(days=i)
        if d.weekday() in DAY_OFF or not free_slots(callback_data.key, d, duration):
            continue
        label = "Bugun" if i == 0 else "Ertaga" if i == 1 else f"{WEEKDAYS[d.weekday()]} {d:%d.%m}"
        kb.button(text=label, callback_data=DayCb(date=d.date().isoformat()))
    kb.adjust(3)
    await call.message.edit_text(f"Usta: <b>{MASTERS[callback_data.key]}</b>\nKunni tanlang:",
                                 reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(DayCb.filter())
async def choose_time(call: CallbackQuery, callback_data: DayCb, state: FSMContext):
    await state.update_data(date=callback_data.date)
    data = await state.get_data()
    day = datetime.fromisoformat(callback_data.date)
    slots = free_slots(data["master"], day, SERVICES[data["service"]][1])
    if not slots:
        return await call.answer("Bu kunda bo'sh vaqt qolmadi", show_alert=True)
    kb = InlineKeyboardBuilder()
    for s in slots:
        kb.button(text=f"{s:%H:%M}", callback_data=TimeCb(hhmm=f"{s:%H%M}"))
    kb.adjust(4)
    await call.message.edit_text(f"📅 {day:%d.%m.%Y} — bo'sh vaqtlar:", reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(TimeCb.filter())
async def time_chosen(call: CallbackQuery, callback_data: TimeCb, state: FSMContext, bot: Bot):
    await state.update_data(time=callback_data.hhmm)
    client = db.execute("SELECT * FROM clients WHERE user_id = ?", (call.from_user.id,)).fetchone()
    await call.answer()
    if client:
        await confirm_booking(call.message, call.from_user.id, state, bot)
    else:
        kb = ReplyKeyboardBuilder()
        kb.button(text="📱 Raqamni yuborish", request_contact=True)
        await state.set_state(Book.phone)
        await call.message.answer("Siz bilan bog'lanish uchun telefon raqamingizni yuboring:",
                                  reply_markup=kb.as_markup(resize_keyboard=True, one_time_keyboard=True))


@router.message(Book.phone, F.contact | F.text)
async def got_phone(message: Message, state: FSMContext, bot: Bot):
    phone = message.contact.phone_number if message.contact else message.text.strip()
    db.execute("INSERT OR REPLACE INTO clients VALUES (?, ?, ?)",
               (message.from_user.id, message.from_user.full_name, phone))
    db.commit()
    await confirm_booking(message, message.from_user.id, state, bot)


async def confirm_booking(message: Message, user_id: int, state: FSMContext, bot: Bot):
    data = await state.get_data()
    await state.clear()
    name, duration, price = SERVICES[data["service"]]
    start_dt = datetime.fromisoformat(data["date"]).replace(hour=int(data["time"][:2]), minute=int(data["time"][2:]))
    end_dt = start_dt + timedelta(minutes=duration)

    # Bir vaqtda ikki kishi tanlagan bo'lsa — qayta tekshiramiz
    if start_dt not in free_slots(data["master"], start_dt, duration):
        return await message.answer("😔 Afsuski, bu vaqt hozirgina band bo'ldi. Boshqa vaqt tanlang.",
                                    reply_markup=main_menu())

    cur = db.execute("INSERT INTO bookings (user_id, service, master, start, end) VALUES (?, ?, ?, ?, ?)",
                     (user_id, data["service"], data["master"], start_dt.isoformat(), end_dt.isoformat()))
    db.commit()
    client = db.execute("SELECT * FROM clients WHERE user_id = ?", (user_id,)).fetchone()
    master = MASTERS[data["master"]]

    await message.answer(
        f"✅ <b>Navbatingiz tasdiqlandi!</b>\n\n{name}\n👤 Usta: {master}\n"
        f"📅 {start_dt:%d.%m.%Y}, ⏰ {start_dt:%H:%M}\n💰 {money(price)}\n\n"
        "1 soat oldin eslatma yuboraman ⏰",
        reply_markup=main_menu(),
    )
    for admin in ADMIN_IDS:
        await bot.send_message(admin, f"🆕 Navbat #{cur.lastrowid}: {start_dt:%d.%m %H:%M} — {master}\n"
                                      f"{name}\n👤 {client['name']} 📱 {client['phone']}")
    await sync_to_sheet([cur.lastrowid, f"{start_dt:%Y-%m-%d %H:%M}", master, name,
                         client["name"], client["phone"], "faol"])


@router.message(F.text == "🗒 Mening navbatlarim")
async def my_bookings(message: Message):
    rows = db.execute(
        "SELECT * FROM bookings WHERE user_id = ? AND status = 'active' AND start > ? ORDER BY start",
        (message.from_user.id, now().isoformat()),
    ).fetchall()
    if not rows:
        return await message.answer("Sizda faol navbat yo'q.")
    for b in rows:
        s = datetime.fromisoformat(b["start"])
        kb = InlineKeyboardBuilder()
        kb.button(text="❌ Bekor qilish", callback_data=CancelCb(id=b["id"]))
        await message.answer(f"{SERVICES[b['service']][0]} — {MASTERS[b['master']]}\n📅 {s:%d.%m.%Y %H:%M}",
                             reply_markup=kb.as_markup())


@router.callback_query(CancelCb.filter())
async def cancel(call: CallbackQuery, callback_data: CancelCb, bot: Bot):
    b = db.execute("SELECT * FROM bookings WHERE id = ? AND user_id = ?",
                   (callback_data.id, call.from_user.id)).fetchone()
    if not b or b["status"] != "active":
        return await call.answer("Navbat topilmadi", show_alert=True)
    db.execute("UPDATE bookings SET status = 'canceled' WHERE id = ?", (b["id"],))
    db.commit()
    await call.message.edit_text(call.message.text + "\n\n❌ Bekor qilindi")
    await call.answer()
    s = datetime.fromisoformat(b["start"])
    for admin in ADMIN_IDS:
        await bot.send_message(admin, f"❌ Navbat #{b['id']} bekor qilindi ({s:%d.%m %H:%M}, {MASTERS[b['master']]})")
    await sync_to_sheet([b["id"], f"{s:%Y-%m-%d %H:%M}", MASTERS[b["master"]], SERVICES[b["service"]][0], "", "", "bekor"])


@router.message(Command("today"), F.from_user.id.in_(ADMIN_IDS))
async def today(message: Message):
    rows = db.execute(
        """SELECT b.*, c.name, c.phone FROM bookings b LEFT JOIN clients c ON c.user_id = b.user_id
           WHERE b.status = 'active' AND b.start LIKE ? ORDER BY b.master, b.start""",
        (now().date().isoformat() + "%",),
    ).fetchall()
    if not rows:
        return await message.answer("Bugun navbatlar yo'q.")
    text = "\n".join(
        f"⏰ {datetime.fromisoformat(r['start']):%H:%M} · {MASTERS[r['master']]} · "
        f"{SERVICES[r['service']][0]} · {r['name']} {r['phone']}"
        for r in rows
    )
    await message.answer(f"📅 <b>Bugungi navbatlar ({len(rows)})</b>\n\n{text}")


# ───────────────────────── Eslatmalar ─────────────────────────
async def reminder_loop(bot: Bot):
    while True:
        soon = (now() + timedelta(hours=1)).isoformat()
        rows = db.execute(
            "SELECT * FROM bookings WHERE status = 'active' AND reminded = 0 AND start <= ? AND start > ?",
            (soon, now().isoformat()),
        ).fetchall()
        for b in rows:
            s = datetime.fromisoformat(b["start"])
            try:
                await bot.send_message(b["user_id"],
                                       f"⏰ Eslatma: bugun soat <b>{s:%H:%M}</b> da {MASTERS[b['master']]} "
                                       f"sizni kutadi.\n📍 {SALON_ADDRESS}")
            except Exception as e:
                logging.warning("Eslatma yuborilmadi: %s", e)
            db.execute("UPDATE bookings SET reminded = 1 WHERE id = ?", (b["id"],))
        db.commit()
        await asyncio.sleep(60)


async def main():
    logging.basicConfig(level=logging.INFO)
    bot = Bot(BOT_TOKEN, default=DefaultBotProperties(parse_mode=ParseMode.HTML))
    dp = Dispatcher()
    dp.include_router(router)
    asyncio.create_task(reminder_loop(bot))
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
