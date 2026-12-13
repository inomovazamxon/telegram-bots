# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
Post Bot — Telegram kanalni avtomatlashtirish.

Imkoniyatlar:
  • Rejali postlar: admin botga istalgan xabar (matn/rasm/video/fayl) yuboradi va
    vaqtini tanlaydi — bot o'z vaqtida kanalga joylaydi. /queue — navbat, o'chirish
  • Majburiy obuna: foydalanuvchi kanal(lar)ga obuna bo'lmaguncha bonusni olmaydi
  • Guruhda: obuna bo'lmaganlarning xabari o'chiriladi va ogohlantiriladi
  • Statistika: obunachilar soni har kuni saqlanadi, /stats — o'sish grafigi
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
from aiogram.enums import ChatType, ParseMode
from aiogram.filters import Command, CommandStart
from aiogram.filters.callback_data import CallbackData
from aiogram.fsm.context import FSMContext
from aiogram.fsm.state import State, StatesGroup
from aiogram.types import CallbackQuery, Message
from aiogram.utils.keyboard import InlineKeyboardBuilder
from dotenv import load_dotenv

BASE = Path(__file__).parent
load_dotenv(BASE / ".env")

BOT_TOKEN = os.getenv("BOT_TOKEN", "")
ADMIN_IDS = {int(x) for x in os.getenv("ADMIN_IDS", "").replace(" ", "").split(",") if x}
CHANNEL_ID = os.getenv("CHANNEL_ID", "")
REQUIRED = [c.strip() for c in os.getenv("REQUIRED_CHANNELS", "").split(",") if c.strip()]
BONUS_TEXT = os.getenv("BONUS_TEXT", "🎁 Rahmat! Obuna tasdiqlandi.")
TZ = ZoneInfo("Asia/Tashkent")

db = sqlite3.connect(BASE / "posts.db")
db.row_factory = sqlite3.Row
db.executescript("""
CREATE TABLE IF NOT EXISTS posts (
    id INTEGER PRIMARY KEY, from_chat INTEGER, message_id INTEGER, preview TEXT,
    publish_at TEXT, status TEXT DEFAULT 'pending');
CREATE TABLE IF NOT EXISTS stats (day TEXT PRIMARY KEY, members INTEGER);
""")


def now() -> datetime:
    return datetime.now(TZ).replace(tzinfo=None)


def is_admin(uid: int) -> bool:
    return uid in ADMIN_IDS


class WhenCb(CallbackData, prefix="when"):
    post_id: int
    opt: str           # now | 1h | 3h | tomorrow | custom


class DelCb(CallbackData, prefix="del"):
    post_id: int


class Schedule(StatesGroup):
    custom_time = State()


router = Router()


# ───────────────────────── Majburiy obuna ─────────────────────────
async def missing_channels(bot: Bot, user_id: int) -> list[str]:
    missing = []
    for ch in REQUIRED:
        try:
            m = await bot.get_chat_member(ch, user_id)
            if m.status in ("left", "kicked"):
                missing.append(ch)
        except Exception as e:  # bot kanalda admin bo'lmasa
            logging.warning("Obunani tekshirib bo'lmadi (%s): %s", ch, e)
    return missing


async def subscribe_kb(bot: Bot, channels: list[str]):
    kb = InlineKeyboardBuilder()
    for ch in channels:
        chat = await bot.get_chat(ch)
        url = f"https://t.me/{chat.username}" if chat.username else (chat.invite_link or "https://t.me")
        kb.button(text=f"➕ {chat.title}", url=url)
    kb.button(text="✅ Obuna bo'ldim", callback_data="check_sub")
    kb.adjust(1)
    return kb.as_markup()


@router.message(CommandStart(), F.chat.type == ChatType.PRIVATE)
async def start(message: Message, bot: Bot):
    if is_admin(message.from_user.id):
        return await message.answer(
            "👋 Admin panel\n\n"
            "• Kanalga post rejalash uchun menga istalgan xabar yuboring (matn, rasm, video...)\n"
            "• /queue — navbatdagi postlar\n• /stats — kanal statistikasi"
        )
    missing = await missing_channels(bot, message.from_user.id)
    if missing:
        return await message.answer("Botdan foydalanish uchun quyidagi kanal(lar)ga obuna bo'ling 👇",
                                    reply_markup=await subscribe_kb(bot, missing))
    await message.answer(BONUS_TEXT)


@router.callback_query(F.data == "check_sub")
async def check_sub(call: CallbackQuery, bot: Bot):
    missing = await missing_channels(bot, call.from_user.id)
    if missing:
        return await call.answer("❗️ Hali barcha kanallarga obuna bo'lmadingiz", show_alert=True)
    await call.message.edit_text("✅ Obuna tasdiqlandi!")
    await call.message.answer(BONUS_TEXT)
    await call.answer()


@router.message(F.chat.type.in_({ChatType.GROUP, ChatType.SUPERGROUP}), F.from_user)
async def group_guard(message: Message, bot: Bot):
    """Guruhda obuna bo'lmaganlarning xabarini o'chiradi (bot guruhda admin bo'lishi kerak)."""
    if not REQUIRED or message.from_user.is_bot or is_admin(message.from_user.id):
        return
    if not await missing_channels(bot, message.from_user.id):
        return
    try:
        await message.delete()
    except Exception:
        return
    warn = await message.answer(
        f"{message.from_user.mention_html()}, guruhda yozish uchun kanalga obuna bo'ling 👇",
        reply_markup=await subscribe_kb(bot, REQUIRED),
    )
    await asyncio.sleep(30)
    try:
        await warn.delete()
    except Exception:
        pass


# ───────────────────────── Rejali postlar (admin) ─────────────────────────
@router.message(Command("queue"), F.chat.type == ChatType.PRIVATE)
async def queue(message: Message):
    if not is_admin(message.from_user.id):
        return
    rows = db.execute("SELECT * FROM posts WHERE status = 'pending' ORDER BY publish_at").fetchall()
    if not rows:
        return await message.answer("📭 Navbat bo'sh.")
    for p in rows:
        kb = InlineKeyboardBuilder()
        kb.button(text="🗑 O'chirish", callback_data=DelCb(post_id=p["id"]))
        t = datetime.fromisoformat(p["publish_at"])
        await message.answer(f"🕐 <b>{t:%d.%m %H:%M}</b>\n{p['preview']}", reply_markup=kb.as_markup())


@router.callback_query(DelCb.filter())
async def delete_post(call: CallbackQuery, callback_data: DelCb):
    if not is_admin(call.from_user.id):
        return await call.answer()
    db.execute("UPDATE posts SET status = 'deleted' WHERE id = ?", (callback_data.post_id,))
    db.commit()
    await call.message.edit_text("🗑 O'chirildi")
    await call.answer()


@router.message(Command("stats"), F.chat.type == ChatType.PRIVATE)
async def stats(message: Message, bot: Bot):
    if not is_admin(message.from_user.id):
        return
    await save_stats(bot)
    rows = db.execute("SELECT * FROM stats ORDER BY day DESC LIMIT 14").fetchall()[::-1]
    if not rows:
        return await message.answer("⚠️ Statistika olinmadi. Bot kanalda admin ekanini tekshiring.")
    current = rows[-1]["members"]
    peak = max(r["members"] for r in rows) or 1
    bars = "\n".join(
        f"<code>{r['day'][5:]} {'█' * max(1, round(r['members'] / peak * 16))} {r['members']}</code>" for r in rows
    )

    def growth(days: int) -> str:
        old = db.execute("SELECT members FROM stats WHERE day <= ? ORDER BY day DESC LIMIT 1",
                         ((now() - timedelta(days=days)).date().isoformat(),)).fetchone()
        return f"{current - old['members']:+}" if old else "—"

    sent = db.execute("SELECT COUNT(*) FROM posts WHERE status = 'sent'").fetchone()[0]
    pending = db.execute("SELECT COUNT(*) FROM posts WHERE status = 'pending'").fetchone()[0]
    await message.answer(
        f"📊 <b>Kanal statistikasi</b>\n\n👥 Obunachilar: <b>{current}</b>\n"
        f"📈 1 kunda: {growth(1)} · 7 kunda: {growth(7)} · 30 kunda: {growth(30)}\n"
        f"📝 Joylangan postlar: {sent} · navbatda: {pending}\n\n{bars}"
    )


@router.message(Schedule.custom_time, F.text)
async def custom_time(message: Message, state: FSMContext):
    data = await state.get_data()
    try:
        t = datetime.strptime(message.text.strip(), "%d.%m %H:%M").replace(year=now().year)
        if t < now():
            t = t.replace(year=t.year + 1)
    except ValueError:
        return await message.answer("Format: <code>KK.OO SS:DD</code>, masalan <code>25.12 09:30</code>")
    await state.clear()
    await set_time(message, data["post_id"], t)


@router.message(F.chat.type == ChatType.PRIVATE)
async def new_post(message: Message):
    """Admin yuborgan har qanday xabar — kanal uchun yangi post."""
    if not is_admin(message.from_user.id):
        return await message.answer("Boshlash uchun /start bosing.")
    preview = (message.text or message.caption or f"[{message.content_type}]")[:80]
    cur = db.execute("INSERT INTO posts (from_chat, message_id, preview, status) VALUES (?, ?, ?, 'draft')",
                     (message.chat.id, message.message_id, preview))
    db.commit()
    pid = cur.lastrowid
    kb = InlineKeyboardBuilder()
    for opt, label in [("now", "⚡ Hozir"), ("1h", "🕐 1 soatdan keyin"), ("3h", "🕒 3 soatdan keyin"),
                       ("tomorrow", "🌅 Ertaga 09:00"), ("custom", "✍️ Vaqtni yozish")]:
        kb.button(text=label, callback_data=WhenCb(post_id=pid, opt=opt))
    kb.adjust(1, 2, 2)
    await message.reply("Qachon joylaymiz?", reply_markup=kb.as_markup())


@router.callback_query(WhenCb.filter())
async def when(call: CallbackQuery, callback_data: WhenCb, state: FSMContext, bot: Bot):
    if not is_admin(call.from_user.id):
        return await call.answer()
    opt = callback_data.opt
    await call.answer()
    if opt == "custom":
        await state.set_state(Schedule.custom_time)
        await state.update_data(post_id=callback_data.post_id)
        return await call.message.edit_text("Vaqtni yozing: <code>KK.OO SS:DD</code> (masalan 25.12 09:30)")
    t = {
        "now": now(),
        "1h": now() + timedelta(hours=1),
        "3h": now() + timedelta(hours=3),
        "tomorrow": (now() + timedelta(days=1)).replace(hour=9, minute=0, second=0, microsecond=0),
    }[opt]
    await set_time(call.message, callback_data.post_id, t, edit=True)
    if opt == "now":
        await publish_due(bot)


async def set_time(message: Message, post_id: int, t: datetime, edit: bool = False):
    db.execute("UPDATE posts SET publish_at = ?, status = 'pending' WHERE id = ?",
               (t.isoformat(timespec="minutes"), post_id))
    db.commit()
    text = f"✅ Post navbatga qo'shildi: <b>{t:%d.%m %H:%M}</b>"
    await (message.edit_text(text) if edit else message.answer(text))


async def publish_due(bot: Bot):
    rows = db.execute("SELECT * FROM posts WHERE status = 'pending' AND publish_at <= ?",
                      (now().isoformat(timespec="minutes"),)).fetchall()
    for p in rows:
        try:
            await bot.copy_message(CHANNEL_ID, p["from_chat"], p["message_id"])
            db.execute("UPDATE posts SET status = 'sent' WHERE id = ?", (p["id"],))
            for admin in ADMIN_IDS:
                await bot.send_message(admin, f"📢 Post joylandi: {p['preview']}")
        except Exception as e:
            db.execute("UPDATE posts SET status = 'error' WHERE id = ?", (p["id"],))
            for admin in ADMIN_IDS:
                await bot.send_message(admin, f"⚠️ Post joylanmadi: {e}")
    db.commit()


async def save_stats(bot: Bot):
    try:
        count = await bot.get_chat_member_count(CHANNEL_ID)
    except Exception as e:
        logging.warning("Statistika olinmadi: %s", e)
        return
    db.execute("INSERT OR REPLACE INTO stats (day, members) VALUES (?, ?)", (now().date().isoformat(), count))
    db.commit()


async def scheduler(bot: Bot):
    last_stats = ""
    while True:
        await publish_due(bot)
        hour = now().strftime("%Y-%m-%d %H")
        if hour != last_stats:          # statistika soatiga bir marta yangilanadi
            await save_stats(bot)
            last_stats = hour
        await asyncio.sleep(30)


async def main():
    logging.basicConfig(level=logging.INFO)
    bot = Bot(BOT_TOKEN, default=DefaultBotProperties(parse_mode=ParseMode.HTML))
    dp = Dispatcher()
    dp.include_router(router)
    asyncio.create_task(scheduler(bot))
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
