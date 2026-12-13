# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
Shop Bot — Telegram onlayn do'kon.

Imkoniyatlar:
  • Katalog: bo'limlar -> mahsulotlar -> mahsulot kartochkasi
  • Savat: miqdorni o'zgartirish, tozalash
  • Buyurtma: ism, telefon (kontakt tugmasi), manzil
  • To'lov: Telegram Payments (Click / Payme) yoki naqd
  • Admin: yangi buyurtma xabari, holatni o'zgartirish (mijozga xabar boradi),
           /admin statistika, /add yangi mahsulot qo'shish
"""
import asyncio
import logging
import os
import sqlite3
from datetime import datetime
from pathlib import Path

from aiogram import Bot, Dispatcher, F, Router
from aiogram.client.default import DefaultBotProperties
from aiogram.enums import ParseMode
from aiogram.filters import Command, CommandStart
from aiogram.filters.callback_data import CallbackData
from aiogram.fsm.context import FSMContext
from aiogram.fsm.state import State, StatesGroup
from aiogram.types import (CallbackQuery, LabeledPrice, Message, PreCheckoutQuery,
                           ReplyKeyboardRemove)
from aiogram.utils.keyboard import InlineKeyboardBuilder, ReplyKeyboardBuilder
from dotenv import load_dotenv

BASE = Path(__file__).parent
load_dotenv(BASE / ".env")

BOT_TOKEN = os.getenv("BOT_TOKEN", "")
ADMIN_IDS = {int(x) for x in os.getenv("ADMIN_IDS", "").replace(" ", "").split(",") if x}
PAYMENT_TOKEN = os.getenv("PAYMENT_TOKEN", "").strip()
SHOP_PHONE = os.getenv("SHOP_PHONE", "+998 90 123 45 67")

STATUSES = {
    "new": "🆕 Yangi",
    "accepted": "✅ Qabul qilindi",
    "shipping": "🚚 Yo'lda",
    "done": "📦 Yetkazildi",
    "canceled": "❌ Bekor qilindi",
}

# ───────────────────────── Ma'lumotlar bazasi ─────────────────────────
db = sqlite3.connect(BASE / "shop.db")
db.row_factory = sqlite3.Row
db.executescript("""
CREATE TABLE IF NOT EXISTS categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS products (
    id INTEGER PRIMARY KEY, category_id INTEGER, name TEXT, description TEXT,
    price INTEGER, photo TEXT
);
CREATE TABLE IF NOT EXISTS cart (user_id INTEGER, product_id INTEGER, qty INTEGER,
    PRIMARY KEY (user_id, product_id));
CREATE TABLE IF NOT EXISTS orders (
    id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, phone TEXT, address TEXT,
    items TEXT, total INTEGER, payment TEXT, paid INTEGER DEFAULT 0,
    status TEXT DEFAULT 'new', created_at TEXT
);
""")

if not db.execute("SELECT 1 FROM categories").fetchone():
    # Namuna mahsulotlar
    db.executemany("INSERT INTO categories (id, name) VALUES (?, ?)",
                   [(1, "👟 Oyoq kiyim"), (2, "👕 Kiyim"), (3, "🎒 Aksessuarlar")])
    db.executemany(
        "INSERT INTO products (category_id, name, description, price) VALUES (?, ?, ?, ?)",
        [
            (1, "Krossovka Nike Air", "Yengil va qulay, 40–45 o'lchamlar", 450_000),
            (1, "Klassik tufli", "Tabiiy charm, qora rang", 380_000),
            (2, "Futbolka Basic", "100% paxta, 5 xil rang", 89_000),
            (2, "Hudi Oversize", "Issiq, ichi junli", 245_000),
            (3, "Ryukzak Urban", "Noutbuk uchun bo'limi bor, 25 L", 199_000),
            (3, "Kepka", "Sozlanadigan o'lcham", 59_000),
        ],
    )
    db.commit()


def money(n: int) -> str:
    return f"{n:,}".replace(",", " ") + " so'm"


def cart_items(user_id: int):
    return db.execute(
        """SELECT p.id, p.name, p.price, c.qty FROM cart c
           JOIN products p ON p.id = c.product_id WHERE c.user_id = ?""",
        (user_id,),
    ).fetchall()


# ───────────────────────── Klaviaturalar ─────────────────────────
class CatCb(CallbackData, prefix="cat"):
    id: int


class ProdCb(CallbackData, prefix="prod"):
    id: int


class CartCb(CallbackData, prefix="cart"):
    action: str          # add | inc | dec | clear | checkout
    id: int = 0


class PayCb(CallbackData, prefix="pay"):
    method: str          # card | cash


class StatusCb(CallbackData, prefix="st"):
    order_id: int
    status: str


def main_menu():
    kb = ReplyKeyboardBuilder()
    for t in ["🛍 Katalog", "🧺 Savat", "📦 Buyurtmalarim", "☎️ Aloqa"]:
        kb.button(text=t)
    kb.adjust(2)
    return kb.as_markup(resize_keyboard=True)


def cart_view(user_id: int):
    items = cart_items(user_id)
    if not items:
        return "🧺 Savatingiz bo'sh.", None
    total = sum(i["price"] * i["qty"] for i in items)
    lines = [f"• {i['name']} × {i['qty']} = {money(i['price'] * i['qty'])}" for i in items]
    text = "🧺 <b>Savat</b>\n\n" + "\n".join(lines) + f"\n\n<b>Jami: {money(total)}</b>"
    kb = InlineKeyboardBuilder()
    for i in items:
        kb.button(text="➖", callback_data=CartCb(action="dec", id=i["id"]))
        kb.button(text=f"{i['name'][:18]} ({i['qty']})", callback_data=CartCb(action="noop", id=i["id"]))
        kb.button(text="➕", callback_data=CartCb(action="inc", id=i["id"]))
    kb.button(text="🗑 Tozalash", callback_data=CartCb(action="clear"))
    kb.button(text="✅ Rasmiylashtirish", callback_data=CartCb(action="checkout"))
    kb.adjust(*([3] * len(items)), 2)
    return text, kb.as_markup()


def status_kb(order_id: int):
    kb = InlineKeyboardBuilder()
    for key, label in STATUSES.items():
        if key != "new":
            kb.button(text=label, callback_data=StatusCb(order_id=order_id, status=key))
    kb.adjust(2)
    return kb.as_markup()


# ───────────────────────── Holatlar (FSM) ─────────────────────────
class Checkout(StatesGroup):
    name = State()
    phone = State()
    address = State()
    payment = State()


class AddProduct(StatesGroup):
    category = State()
    name = State()
    price = State()
    description = State()
    photo = State()


router = Router()


# ───────────────────────── Foydalanuvchi ─────────────────────────
@router.message(CommandStart())
async def start(message: Message, state: FSMContext):
    await state.clear()
    await message.answer(
        f"Assalomu alaykum, {message.from_user.first_name}! 👋\n"
        "Do'konimizga xush kelibsiz. Quyidagi menyudan tanlang:",
        reply_markup=main_menu(),
    )


@router.message(F.text == "🛍 Katalog")
async def catalog(message: Message):
    kb = InlineKeyboardBuilder()
    for c in db.execute("SELECT * FROM categories"):
        kb.button(text=c["name"], callback_data=CatCb(id=c["id"]))
    kb.adjust(1)
    await message.answer("Bo'limni tanlang:", reply_markup=kb.as_markup())


@router.callback_query(CatCb.filter())
async def show_category(call: CallbackQuery, callback_data: CatCb):
    kb = InlineKeyboardBuilder()
    for p in db.execute("SELECT * FROM products WHERE category_id = ?", (callback_data.id,)):
        kb.button(text=f"{p['name']} — {money(p['price'])}", callback_data=ProdCb(id=p["id"]))
    kb.adjust(1)
    if call.message.text:
        await call.message.edit_text("Mahsulotni tanlang:", reply_markup=kb.as_markup())
    else:  # rasmli xabarni matnga aylantirib bo'lmaydi — yangisini yuboramiz
        await call.message.answer("Mahsulotni tanlang:", reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(ProdCb.filter())
async def show_product(call: CallbackQuery, callback_data: ProdCb):
    p = db.execute("SELECT * FROM products WHERE id = ?", (callback_data.id,)).fetchone()
    if not p:
        return await call.answer("Mahsulot topilmadi", show_alert=True)
    text = f"<b>{p['name']}</b>\n\n{p['description']}\n\n💰 Narxi: <b>{money(p['price'])}</b>"
    kb = InlineKeyboardBuilder()
    kb.button(text="🧺 Savatga qo'shish", callback_data=CartCb(action="add", id=p["id"]))
    kb.button(text="⬅️ Orqaga", callback_data=CatCb(id=p["category_id"]))
    kb.adjust(1)
    if p["photo"]:
        await call.message.answer_photo(p["photo"], caption=text, reply_markup=kb.as_markup())
    else:
        await call.message.answer(text, reply_markup=kb.as_markup())
    await call.answer()


@router.callback_query(CartCb.filter(F.action == "add"))
async def add_to_cart(call: CallbackQuery, callback_data: CartCb):
    db.execute(
        """INSERT INTO cart (user_id, product_id, qty) VALUES (?, ?, 1)
           ON CONFLICT(user_id, product_id) DO UPDATE SET qty = qty + 1""",
        (call.from_user.id, callback_data.id),
    )
    db.commit()
    await call.answer("✅ Savatga qo'shildi")


@router.message(F.text == "🧺 Savat")
async def show_cart(message: Message):
    text, kb = cart_view(message.from_user.id)
    await message.answer(text, reply_markup=kb)


@router.callback_query(CartCb.filter(F.action.in_({"inc", "dec", "clear", "noop"})))
async def edit_cart(call: CallbackQuery, callback_data: CartCb):
    uid = call.from_user.id
    if callback_data.action == "noop":
        return await call.answer()
    if callback_data.action == "clear":
        db.execute("DELETE FROM cart WHERE user_id = ?", (uid,))
    else:
        delta = 1 if callback_data.action == "inc" else -1
        db.execute("UPDATE cart SET qty = qty + ? WHERE user_id = ? AND product_id = ?",
                   (delta, uid, callback_data.id))
        db.execute("DELETE FROM cart WHERE qty <= 0")
    db.commit()
    text, kb = cart_view(uid)
    await call.message.edit_text(text, reply_markup=kb)
    await call.answer()


# ── Buyurtmani rasmiylashtirish ──
@router.callback_query(CartCb.filter(F.action == "checkout"))
async def checkout(call: CallbackQuery, state: FSMContext):
    if not cart_items(call.from_user.id):
        return await call.answer("Savat bo'sh", show_alert=True)
    await state.set_state(Checkout.name)
    await call.message.answer("Ismingizni kiriting:", reply_markup=ReplyKeyboardRemove())
    await call.answer()


@router.message(Checkout.name, F.text)
async def checkout_name(message: Message, state: FSMContext):
    await state.update_data(name=message.text.strip())
    kb = ReplyKeyboardBuilder()
    kb.button(text="📱 Raqamni yuborish", request_contact=True)
    await state.set_state(Checkout.phone)
    await message.answer("Telefon raqamingizni yuboring:",
                         reply_markup=kb.as_markup(resize_keyboard=True, one_time_keyboard=True))


@router.message(Checkout.phone, F.contact | F.text)
async def checkout_phone(message: Message, state: FSMContext):
    phone = message.contact.phone_number if message.contact else message.text.strip()
    await state.update_data(phone=phone)
    await state.set_state(Checkout.address)
    await message.answer("Yetkazib berish manzilini yozing (shahar, ko'cha, uy):",
                         reply_markup=ReplyKeyboardRemove())


@router.message(Checkout.address, F.text)
async def checkout_address(message: Message, state: FSMContext):
    await state.update_data(address=message.text.strip())
    data = await state.get_data()
    items = cart_items(message.from_user.id)
    total = sum(i["price"] * i["qty"] for i in items)
    lines = "\n".join(f"• {i['name']} × {i['qty']}" for i in items)
    kb = InlineKeyboardBuilder()
    if PAYMENT_TOKEN:
        kb.button(text="💳 Onlayn to'lash", callback_data=PayCb(method="card"))
    kb.button(text="💵 Naqd (yetkazganda)", callback_data=PayCb(method="cash"))
    kb.adjust(1)
    await state.set_state(Checkout.payment)
    await message.answer(
        f"📋 <b>Buyurtmangiz</b>\n\n{lines}\n\n"
        f"👤 {data['name']}\n📱 {data['phone']}\n📍 {data['address']}\n\n"
        f"<b>Jami: {money(total)}</b>\n\nTo'lov usulini tanlang:",
        reply_markup=kb.as_markup(),
    )


@router.callback_query(Checkout.payment, PayCb.filter())
async def checkout_payment(call: CallbackQuery, callback_data: PayCb, state: FSMContext, bot: Bot):
    data = await state.get_data()
    uid = call.from_user.id
    items = cart_items(uid)
    if not items:
        await state.clear()
        return await call.answer("Savat bo'sh", show_alert=True)
    total = sum(i["price"] * i["qty"] for i in items)
    items_text = "\n".join(f"• {i['name']} × {i['qty']} = {money(i['price'] * i['qty'])}" for i in items)

    cur = db.execute(
        """INSERT INTO orders (user_id, name, phone, address, items, total, payment, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)""",
        (uid, data["name"], data["phone"], data["address"], items_text, total,
         callback_data.method, datetime.now().isoformat(timespec="minutes")),
    )
    order_id = cur.lastrowid
    db.execute("DELETE FROM cart WHERE user_id = ?", (uid,))
    db.commit()
    await state.clear()
    await call.message.edit_reply_markup(reply_markup=None)

    if callback_data.method == "card":
        # Telegram Payments: summa tiyinda yuboriladi (so'm × 100)
        await bot.send_invoice(
            chat_id=uid,
            title=f"Buyurtma #{order_id}",
            description=f"{len(items)} xil mahsulot",
            payload=f"order:{order_id}",
            provider_token=PAYMENT_TOKEN,
            currency="UZS",
            prices=[LabeledPrice(label=f"Buyurtma #{order_id}", amount=total * 100)],
        )
    else:
        await call.message.answer(
            f"✅ Buyurtma #{order_id} qabul qilindi! Operator tez orada bog'lanadi.",
            reply_markup=main_menu(),
        )
    await notify_admins(bot, order_id)
    await call.answer()


@router.pre_checkout_query()
async def pre_checkout(query: PreCheckoutQuery):
    await query.answer(ok=True)


@router.message(F.successful_payment)
async def paid(message: Message, bot: Bot):
    order_id = int(message.successful_payment.invoice_payload.split(":")[1])
    db.execute("UPDATE orders SET paid = 1 WHERE id = ?", (order_id,))
    db.commit()
    await message.answer(f"💳 To'lov qabul qilindi! Buyurtma #{order_id} tayyorlanmoqda.",
                         reply_markup=main_menu())
    for admin in ADMIN_IDS:
        await bot.send_message(admin, f"💳 Buyurtma #{order_id} onlayn to'landi.")


async def notify_admins(bot: Bot, order_id: int):
    o = db.execute("SELECT * FROM orders WHERE id = ?", (order_id,)).fetchone()
    pay = "💳 Onlayn" if o["payment"] == "card" else "💵 Naqd"
    text = (f"🆕 <b>Yangi buyurtma #{o['id']}</b>\n\n{o['items']}\n\n"
            f"<b>Jami: {money(o['total'])}</b> ({pay})\n"
            f"👤 {o['name']}\n📱 {o['phone']}\n📍 {o['address']}")
    for admin in ADMIN_IDS:
        await bot.send_message(admin, text, reply_markup=status_kb(order_id))


@router.message(F.text == "📦 Buyurtmalarim")
async def my_orders(message: Message):
    rows = db.execute(
        "SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 5", (message.from_user.id,)
    ).fetchall()
    if not rows:
        return await message.answer("Sizda hali buyurtmalar yo'q.")
    text = "\n\n".join(
        f"<b>#{o['id']}</b> — {money(o['total'])}\n{STATUSES[o['status']]}"
        f"{' · 💳 to‘langan' if o['paid'] else ''}\n<i>{o['created_at'].replace('T', ' ')}</i>"
        for o in rows
    )
    await message.answer("📦 <b>Oxirgi buyurtmalaringiz</b>\n\n" + text)


@router.message(F.text == "☎️ Aloqa")
async def contact(message: Message):
    await message.answer(f"☎️ Telefon: {SHOP_PHONE}\n🕘 Ish vaqti: 09:00 – 21:00")


# ───────────────────────── Admin ─────────────────────────
@router.callback_query(StatusCb.filter())
async def change_status(call: CallbackQuery, callback_data: StatusCb, bot: Bot):
    if call.from_user.id not in ADMIN_IDS:
        return await call.answer("Ruxsat yo'q", show_alert=True)
    o = db.execute("SELECT * FROM orders WHERE id = ?", (callback_data.order_id,)).fetchone()
    db.execute("UPDATE orders SET status = ? WHERE id = ?", (callback_data.status, o["id"]))
    db.commit()
    label = STATUSES[callback_data.status]
    await bot.send_message(o["user_id"], f"📦 Buyurtma #{o['id']} holati: <b>{label}</b>")
    await call.answer(f"Holat: {label}")
    await call.message.edit_text(call.message.html_text + f"\n\n<b>Holat: {label}</b>",
                                 reply_markup=status_kb(o["id"]))


@router.message(Command("admin"), F.from_user.id.in_(ADMIN_IDS))
async def admin_stats(message: Message):
    today = datetime.now().date().isoformat()
    t = db.execute("SELECT COUNT(*), COALESCE(SUM(total),0) FROM orders WHERE created_at LIKE ?",
                   (today + "%",)).fetchone()
    a = db.execute("SELECT COUNT(*), COALESCE(SUM(total),0) FROM orders WHERE status != 'canceled'").fetchone()
    new = db.execute("SELECT COUNT(*) FROM orders WHERE status = 'new'").fetchone()[0]
    await message.answer(
        "📊 <b>Statistika</b>\n\n"
        f"Bugun: {t[0]} ta buyurtma, {money(t[1])}\n"
        f"Jami: {a[0]} ta buyurtma, {money(a[1])}\n"
        f"Ko'rib chiqilmagan: {new} ta\n\n"
        "Yangi mahsulot qo'shish: /add"
    )


@router.message(Command("add"), F.from_user.id.in_(ADMIN_IDS))
async def add_start(message: Message, state: FSMContext):
    kb = InlineKeyboardBuilder()
    for c in db.execute("SELECT * FROM categories"):
        kb.button(text=c["name"], callback_data=f"addcat:{c['id']}")
    kb.adjust(1)
    await state.set_state(AddProduct.category)
    await message.answer("Qaysi bo'limga qo'shamiz?", reply_markup=kb.as_markup())


@router.callback_query(AddProduct.category, F.data.startswith("addcat:"))
async def add_category(call: CallbackQuery, state: FSMContext):
    await state.update_data(category_id=int(call.data.split(":")[1]))
    await state.set_state(AddProduct.name)
    await call.message.answer("Mahsulot nomi:")
    await call.answer()


@router.message(AddProduct.name, F.text)
async def add_name(message: Message, state: FSMContext):
    await state.update_data(name=message.text.strip())
    await state.set_state(AddProduct.price)
    await message.answer("Narxi (so'mda, faqat raqam):")


@router.message(AddProduct.price, F.text)
async def add_price(message: Message, state: FSMContext):
    digits = message.text.replace(" ", "")
    if not digits.isdigit():
        return await message.answer("Faqat raqam kiriting, masalan: 150000")
    await state.update_data(price=int(digits))
    await state.set_state(AddProduct.description)
    await message.answer("Qisqa tavsif:")


@router.message(AddProduct.description, F.text)
async def add_description(message: Message, state: FSMContext):
    await state.update_data(description=message.text.strip())
    await state.set_state(AddProduct.photo)
    await message.answer("Mahsulot rasmini yuboring (yoki /skip):")


@router.message(AddProduct.photo, F.photo | Command("skip"))
async def add_photo(message: Message, state: FSMContext):
    data = await state.get_data()
    photo = message.photo[-1].file_id if message.photo else None
    db.execute("INSERT INTO products (category_id, name, description, price, photo) VALUES (?, ?, ?, ?, ?)",
               (data["category_id"], data["name"], data["description"], data["price"], photo))
    db.commit()
    await state.clear()
    await message.answer(f"✅ «{data['name']}» qo'shildi!")


async def main():
    logging.basicConfig(level=logging.INFO)
    bot = Bot(BOT_TOKEN, default=DefaultBotProperties(parse_mode=ParseMode.HTML))
    dp = Dispatcher()
    dp.include_router(router)
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
