# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
Food Bot — kafe uchun yetkazib berish boti.

Imkoniyatlar:
  • Menyu: bo'lim -> taom -> miqdor
  • Savat va buyurtma
  • Geolokatsiya bo'yicha masofa va yetkazish narxi avtomatik hisoblanadi
  • Buyurtma kuryerlar guruhiga xarita bilan yuboriladi:
      «✅ Qabul qildim» -> mijozga «kuryer yo'lda», «📦 Yetkazildi» -> yakunlanadi
  • Kunlik hisobot adminlarga avtomatik (va /report buyrug'i)
"""
import asyncio
import logging
import math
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
from aiogram.types import CallbackQuery, Message, ReplyKeyboardRemove
from aiogram.utils.keyboard import InlineKeyboardBuilder, ReplyKeyboardBuilder
from dotenv import load_dotenv

BASE = Path(__file__).parent
load_dotenv(BASE / ".env")

BOT_TOKEN = os.getenv("BOT_TOKEN", "")
ADMIN_IDS = {int(x) for x in os.getenv("ADMIN_IDS", "").replace(" ", "").split(",") if x}
CAFE_NAME = os.getenv("CAFE_NAME", "Lazzat Kafe")
COURIER_CHAT_ID = int(os.getenv("COURIER_CHAT_ID") or 0)
CAFE_LAT = float(os.getenv("CAFE_LAT", "41.311081"))
CAFE_LON = float(os.getenv("CAFE_LON", "69.240562"))
DELIVERY_BASE = int(os.getenv("DELIVERY_BASE", "8000"))
DELIVERY_PER_KM = int(os.getenv("DELIVERY_PER_KM", "2000"))
DELIVERY_MAX_KM = float(os.getenv("DELIVERY_MAX_KM", "15"))
REPORT_HOUR = int(os.getenv("REPORT_HOUR", "23"))
TZ = ZoneInfo("Asia/Tashkent")

# ───────────── Menyu — o'zingizga moslang: id: (bo'lim, nomi, narx) ─────────────
MENU = {
    1: ("🍔 Burgerlar", "Klassik burger", 32_000),
    2: ("🍔 Burgerlar", "Cheeseburger", 36_000),
    3: ("🍔 Burgerlar", "Dabl burger", 48_000),
    4: ("🍕 Pitsa", "Margarita", 65_000),
    5: ("🍕 Pitsa", "Pepperoni", 79_000),
    6: ("🍕 Pitsa", "To'rt pishloq", 85_000),
    7: ("🌯 Lavash", "Tovuqli lavash", 28_000),
    8: ("🌯 Lavash", "Go'shtli lavash", 34_000),
    9: ("🥤 Ichimliklar", "Coca-Cola 0.5", 9_000),
    10: ("🥤 Ichimliklar", "Limonad", 15_000),
}
CATEGORIES = list(dict.fromkeys(c for c, _, _ in MENU.values()))

STATUS = {"new": "🆕 Yangi", "taken": "🚚 Kuryer yo'lda", "done": "✅ Yetkazildi"}

db = sqlite3.connect(BASE / "food.db")
db.row_factory = sqlite3.Row
db.execute("""CREATE TABLE IF NOT EXISTS orders (
    id INTEGER PRIMARY KEY, user_id INTEGER, phone TEXT, items TEXT, food_sum INTEGER,
    delivery INTEGER, distance REAL, lat REAL, lon REAL, status TEXT DEFAULT 'new',
    courier TEXT, courier_id INTEGER, created_at TEXT)""")
db.commit()

# Savat xotirada saqlanadi: {user_id: {item_id: soni}}
carts: dict[int, dict[int, int]] = {}


def now() -> datetime:
    return datetime.now(TZ).replace(tzinfo=None)


def money(n: int) -> str:
    return f"{n:,}".replace(",", " ") + " so'm"


def distance_km(lat1, lon1, lat2, lon2) -> float:
    """Ikki nuqta orasidagi masofa (Haversine formulasi), km."""
    r = 6371
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = math.radians(lat2 - lat1), math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * r * math.asin(math.sqrt(a))


def cart_total(uid: int) -> int:
    return sum(MENU[i][2] * q for i, q in carts.get(uid, {}).items())


def cart_text(uid: int) -> str:
    return "\n".join(f"• {MENU[i][1]} × {q} = {money(MENU[i][2] * q)}" for i, q in carts.get(uid, {}).items())


class CatCb(CallbackData, prefix="c"):
    i: int


class ItemCb(CallbackData, prefix="i"):
    id: int


class QtyCb(CallbackData, prefix="q"):
    id: int
    n: int


class CourierCb(CallbackData, prefix="cr"):
    order_id: int
    action: str      # take | done


class Order(StatesGroup):
    location = State()
    phone = State()
    confirm = State()


def main_menu():
    kb = ReplyKeyboardBuilder()
    for t in ["🍽 Menyu", "🧺 Savat", "📦 Buyurtmalarim", "ℹ️ Biz haqimizda"]:
        kb.button(text=t)
    kb.adjust(2)
    return kb.as_markup(resize_keyboard=True)


router = Router()


@router.message(CommandStart())
async def start(message: Message, state: FSMContext):
    await state.clear()
    await message.answer(f"Xush kelibsiz! 🍔 <b>{CAFE_NAME}</b> — issiq taomlar uyingizgacha.",
                         reply_markup=main_menu())


@router.message(F.text == "ℹ️ Biz haqimizda")
async def about(message: Message):
    await message.answer(f"🍔 {CAFE_NAME}\n🕙 Har kuni 10:00 – 23:00\n🚚 Yetkazish: "
                         f"{money(DELIVERY_BASE)} + {money(DELIVERY_PER_KM)}/km, {DELIVERY_MAX_KM:g} km gacha")
    await message.answer_location(CAFE_LAT, CAFE_LON)


@router.message(F.text == "🍽 Menyu")
async def menu(message: Message):
    kb = InlineKeyboardBuilder()
    for i, c in enumerate(CATEGORIES):
        kb.button(text=c, callback_data=CatCb(i=i))
    kb.adjust(2)
    await message.answer("Nima buyurtma qilamiz?", reply_markup=kb.as_markup())


@router.callback_query(CatCb.filter())
async def category(call: CallbackQuery, callback_data: CatCb):
    cat = CATEGORIES[callback_data.i]
    kb = InlineKeyboardBuilder()
    for item_id, (c, name, price) in MENU.items():
        if c == cat:
            kb.button(text=f"{name} — {money(price)}", callback_data=ItemCb(id=item_id))
    kb.adjust(1)
    await call.message.edit_text(f"{cat}:", reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(ItemCb.filter())
async def item(call: CallbackQuery, callback_data: ItemCb):
    _, name, price = MENU[callback_data.id]
    kb = InlineKeyboardBuilder()
    for n in range(1, 6):
        kb.button(text=str(n), callback_data=QtyCb(id=callback_data.id, n=n))
    kb.adjust(5)
    await call.message.edit_text(f"<b>{name}</b> — {money(price)}\nNechta?", reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(QtyCb.filter())
async def add(call: CallbackQuery, callback_data: QtyCb):
    cart = carts.setdefault(call.from_user.id, {})
    cart[callback_data.id] = cart.get(callback_data.id, 0) + callback_data.n
    await call.message.edit_text(f"✅ {MENU[callback_data.id][1]} × {callback_data.n} savatga qo'shildi.\n"
                                 f"Savatda: {money(cart_total(call.from_user.id))}")
    await call.answer()


@router.message(F.text == "🧺 Savat")
async def show_cart(message: Message):
    uid = message.from_user.id
    if not carts.get(uid):
        return await message.answer("🧺 Savat bo'sh. «🍽 Menyu» dan tanlang.")
    kb = InlineKeyboardBuilder()
    kb.button(text="🗑 Tozalash", callback_data="clear")
    kb.button(text="🚀 Buyurtma berish", callback_data="order")
    await message.answer(f"🧺 <b>Savat</b>\n\n{cart_text(uid)}\n\n<b>Jami: {money(cart_total(uid))}</b>",
                         reply_markup=kb.as_markup())


@router.callback_query(F.data == "clear")
async def clear(call: CallbackQuery):
    carts.pop(call.from_user.id, None)
    await call.message.edit_text("🗑 Savat tozalandi.")
    await call.answer()


@router.callback_query(F.data == "order")
async def ask_location(call: CallbackQuery, state: FSMContext):
    if not carts.get(call.from_user.id):
        return await call.answer("Savat bo'sh", show_alert=True)
    kb = ReplyKeyboardBuilder()
    kb.button(text="📍 Joylashuvni yuborish", request_location=True)
    await state.set_state(Order.location)
    await call.message.answer("📍 Joylashuvingizni yuboring — yetkazish narxini hisoblayman:",
                              reply_markup=kb.as_markup(resize_keyboard=True, one_time_keyboard=True))
    await call.answer()


@router.message(Order.location, F.location)
async def got_location(message: Message, state: FSMContext):
    lat, lon = message.location.latitude, message.location.longitude
    km = distance_km(CAFE_LAT, CAFE_LON, lat, lon)
    if km > DELIVERY_MAX_KM:
        await state.clear()
        return await message.answer(f"😔 Kechirasiz, {km:.1f} km — biz {DELIVERY_MAX_KM:g} km gacha yetkazamiz.",
                                    reply_markup=main_menu())
    fee = DELIVERY_BASE + round(km) * DELIVERY_PER_KM
    await state.update_data(lat=lat, lon=lon, km=round(km, 1), fee=fee)
    kb = ReplyKeyboardBuilder()
    kb.button(text="📱 Raqamni yuborish", request_contact=True)
    await state.set_state(Order.phone)
    await message.answer(f"🚚 Masofa: {km:.1f} km — yetkazish {money(fee)}\n\nTelefon raqamingizni yuboring:",
                         reply_markup=kb.as_markup(resize_keyboard=True, one_time_keyboard=True))


@router.message(Order.location)
async def need_location(message: Message):
    await message.answer("Iltimos, «📍 Joylashuvni yuborish» tugmasini bosing.")


@router.message(Order.phone, F.contact | F.text)
async def got_phone(message: Message, state: FSMContext):
    phone = message.contact.phone_number if message.contact else message.text.strip()
    await state.update_data(phone=phone)
    data = await state.get_data()
    uid = message.from_user.id
    total = cart_total(uid) + data["fee"]
    kb = InlineKeyboardBuilder()
    kb.button(text="✅ Tasdiqlash", callback_data="confirm")
    kb.button(text="❌ Bekor qilish", callback_data="cancel")
    await state.set_state(Order.confirm)
    await message.answer("Ma'lumotlar qabul qilindi.", reply_markup=ReplyKeyboardRemove())
    await message.answer(
        f"📋 <b>Buyurtma</b>\n\n{cart_text(uid)}\n\n🍽 Taomlar: {money(cart_total(uid))}\n"
        f"🚚 Yetkazish ({data['km']} km): {money(data['fee'])}\n<b>💰 Jami: {money(total)}</b>\n"
        f"📱 {phone}\n\nTo'lov — kuryerga naqd yoki karta orqali.",
        reply_markup=kb.as_markup(),
    )


@router.callback_query(Order.confirm, F.data == "cancel")
async def cancel(call: CallbackQuery, state: FSMContext):
    await state.clear()
    await call.message.edit_text("❌ Buyurtma bekor qilindi.")
    await call.message.answer("Menyu:", reply_markup=main_menu())
    await call.answer()


@router.callback_query(Order.confirm, F.data == "confirm")
async def confirm(call: CallbackQuery, state: FSMContext, bot: Bot):
    data = await state.get_data()
    await state.clear()
    uid = call.from_user.id
    items, food = cart_text(uid), cart_total(uid)
    cur = db.execute(
        """INSERT INTO orders (user_id, phone, items, food_sum, delivery, distance, lat, lon, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)""",
        (uid, data["phone"], items, food, data["fee"], data["km"], data["lat"], data["lon"],
         now().isoformat(timespec="minutes")),
    )
    db.commit()
    order_id = cur.lastrowid
    carts.pop(uid, None)
    await call.message.edit_text(f"✅ Buyurtma #{order_id} qabul qilindi! Kuryer tayinlanishi bilan xabar beraman.")
    await call.message.answer("Rahmat! 🙏", reply_markup=main_menu())
    await call.answer()

    target = COURIER_CHAT_ID or next(iter(ADMIN_IDS), 0)
    if target:
        kb = InlineKeyboardBuilder()
        kb.button(text="✅ Qabul qildim", callback_data=CourierCb(order_id=order_id, action="take"))
        await bot.send_location(target, data["lat"], data["lon"])
        await bot.send_message(
            target,
            f"🆕 <b>Buyurtma #{order_id}</b>\n\n{items}\n\n💰 Jami: {money(food + data['fee'])} "
            f"(yetkazish {money(data['fee'])})\n📍 {data['km']} km\n📱 {data['phone']}",
            reply_markup=kb.as_markup(),
        )


@router.callback_query(CourierCb.filter())
async def courier_action(call: CallbackQuery, callback_data: CourierCb, bot: Bot):
    o = db.execute("SELECT * FROM orders WHERE id = ?", (callback_data.order_id,)).fetchone()
    courier = call.from_user.full_name
    if callback_data.action == "take":
        if o["status"] != "new":
            return await call.answer(f"Bu buyurtmani {o['courier']} olgan", show_alert=True)
        db.execute("UPDATE orders SET status = 'taken', courier = ?, courier_id = ? WHERE id = ?",
                   (courier, call.from_user.id, o["id"]))
        db.commit()
        kb = InlineKeyboardBuilder()
        kb.button(text="📦 Yetkazildi", callback_data=CourierCb(order_id=o["id"], action="done"))
        await call.message.edit_text(call.message.html_text + f"\n\n🚚 Kuryer: <b>{courier}</b>",
                                     reply_markup=kb.as_markup())
        await bot.send_message(o["user_id"], f"🚚 Buyurtma #{o['id']} yo'lda! Kuryer: {courier}")
    else:
        if o["courier_id"] != call.from_user.id:
            return await call.answer("Faqat buyurtmani olgan kuryer yakunlay oladi", show_alert=True)
        db.execute("UPDATE orders SET status = 'done' WHERE id = ?", (o["id"],))
        db.commit()
        await call.message.edit_text(call.message.html_text + "\n✅ Yetkazildi")
        await bot.send_message(o["user_id"], f"✅ Buyurtma #{o['id']} yetkazildi. Yoqimli ishtaha! 😋")
    await call.answer()


@router.message(F.text == "📦 Buyurtmalarim")
async def my_orders(message: Message):
    rows = db.execute("SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 5",
                      (message.from_user.id,)).fetchall()
    if not rows:
        return await message.answer("Hali buyurtma bermagansiz.")
    await message.answer("\n\n".join(
        f"<b>#{o['id']}</b> — {money(o['food_sum'] + o['delivery'])}\n{STATUS[o['status']]}" for o in rows))


# ───────────────────────── Kunlik hisobot ─────────────────────────
def report_text(day: str) -> str:
    r = db.execute(
        """SELECT COUNT(*) AS n, COALESCE(SUM(food_sum), 0) AS food, COALESCE(SUM(delivery), 0) AS dlv,
                  COALESCE(AVG(distance), 0) AS km, SUM(status = 'done') AS done
           FROM orders WHERE created_at LIKE ?""", (day + "%",)
    ).fetchone()
    couriers = db.execute(
        "SELECT courier, COUNT(*) AS n FROM orders WHERE created_at LIKE ? AND courier IS NOT NULL GROUP BY courier",
        (day + "%",),
    ).fetchall()
    c_lines = "\n".join(f"  • {c['courier']}: {c['n']} ta" for c in couriers) or "  —"
    return (f"📊 <b>Hisobot: {day}</b>\n\n"
            f"Buyurtmalar: {r['n']} ta (yetkazilgan: {r['done'] or 0})\n"
            f"Taomlar: {money(r['food'])}\nYetkazish: {money(r['dlv'])}\n"
            f"<b>Jami tushum: {money(r['food'] + r['dlv'])}</b>\n"
            f"O'rtacha masofa: {r['km']:.1f} km\n\nKuryerlar:\n{c_lines}")


@router.message(Command("report"), F.from_user.id.in_(ADMIN_IDS))
async def report(message: Message):
    await message.answer(report_text(now().date().isoformat()))


async def daily_report_loop(bot: Bot):
    while True:
        t = now()
        target = t.replace(hour=REPORT_HOUR, minute=0, second=0, microsecond=0)
        if target <= t:
            target += timedelta(days=1)
        await asyncio.sleep((target - t).total_seconds())
        text = report_text(target.date().isoformat())
        for admin in ADMIN_IDS:
            try:
                await bot.send_message(admin, text)
            except Exception as e:
                logging.warning("Hisobot yuborilmadi: %s", e)


async def main():
    logging.basicConfig(level=logging.INFO)
    bot = Bot(BOT_TOKEN, default=DefaultBotProperties(parse_mode=ParseMode.HTML))
    dp = Dispatcher()
    dp.include_router(router)
    asyncio.create_task(daily_report_loop(bot))
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
