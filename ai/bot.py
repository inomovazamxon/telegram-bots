# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
AI Yordamchi — mijozlarni 24/7 qo'llab-quvvatlovchi bot (Claude API).

Imkoniyatlar:
  • knowledge.txt dagi kompaniya ma'lumotlari asosida javob beradi (o'ylab topmaydi)
  • Mijoz qaysi tilda yozsa (o'zbek / rus) — shu tilda javob
  • Suhbat tarixi saqlanadi — oldingi savollarni eslab qoladi
  • «👨‍💼 Operator» — suhbat jonli operatorga o'tadi; operator mijoz xabariga
    Reply qilib javob beradi, javob mijozga yetkaziladi
  • /clear — tarixni tozalash, /stats — admin statistikasi
"""
import asyncio
import logging
import os
import re
import sqlite3
from datetime import datetime
from pathlib import Path

import anthropic
from aiogram import Bot, Dispatcher, F, Router
from aiogram.enums import ChatAction, ChatType
from aiogram.filters import Command, CommandStart
from aiogram.types import Message, ReactionTypeEmoji
from aiogram.utils.keyboard import ReplyKeyboardBuilder
from dotenv import load_dotenv

BASE = Path(__file__).parent
load_dotenv(BASE / ".env")

BOT_TOKEN = os.getenv("BOT_TOKEN", "")
ADMIN_IDS = {int(x) for x in os.getenv("ADMIN_IDS", "").replace(" ", "").split(",") if x}
OPERATOR_CHAT_ID = int(os.getenv("OPERATOR_CHAT_ID") or 0)
HISTORY_LIMIT = 20          # modelga yuboriladigan oxirgi xabarlar soni
MODEL = "claude-opus-5-5"

KNOWLEDGE = (BASE / "knowledge.txt").read_text(encoding="utf-8")
SYSTEM_PROMPT = f"""Siz kompaniyaning Telegram'dagi mijozlarni qo'llab-quvvatlash yordamchisisiz.

Qoidalar:
- Faqat quyidagi KOMPANIYA MA'LUMOTLARI ga tayanib javob bering. U yerda yo'q narsani o'ylab topmang:
  aniq javob bo'lmasa, buni ochiq ayting va «👨‍💼 Operator» tugmasini bosishni taklif qiling.
- Mijoz qaysi tilda yozsa (o'zbek yoki rus), o'sha tilda javob bering.
- Qisqa va samimiy yozing: odatda 1–4 gap. Telegram uchun oddiy matn ishlating —
  Markdown belgilari (**, #, ```) ishlatmang. Kerak bo'lsa 1–2 ta emoji qo'shing.
- Mijoz shikoyat qilsa yoki jonli odam bilan gaplashmoqchi bo'lsa — operator tugmasini taklif qiling.

KOMPANIYA MA'LUMOTLARI:
{KNOWLEDGE}"""

# Kalit ANTHROPIC_API_KEY dan yoki `ant auth login` profilidan olinadi
claude = anthropic.AsyncAnthropic()

db = sqlite3.connect(BASE / "ai.db")
db.row_factory = sqlite3.Row
db.executescript("""
CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY, user_id INTEGER, role TEXT, content TEXT, created_at TEXT);
CREATE TABLE IF NOT EXISTS operator_mode (user_id INTEGER PRIMARY KEY);
""")

OPERATOR_BTN = "👨‍💼 Operator"
BACK_BTN = "🤖 AI yordamchiga qaytish"


def menu(operator: bool = False):
    kb = ReplyKeyboardBuilder()
    kb.button(text=BACK_BTN if operator else OPERATOR_BTN)
    return kb.as_markup(resize_keyboard=True)


def in_operator_mode(uid: int) -> bool:
    return db.execute("SELECT 1 FROM operator_mode WHERE user_id = ?", (uid,)).fetchone() is not None


def history(uid: int) -> list[dict]:
    rows = db.execute("SELECT role, content FROM messages WHERE user_id = ? ORDER BY id DESC LIMIT ?",
                      (uid, HISTORY_LIMIT)).fetchall()[::-1]
    # Tarix foydalanuvchi xabari bilan boshlanishi kerak
    while rows and rows[0]["role"] != "user":
        rows = rows[1:]
    return [{"role": r["role"], "content": r["content"]} for r in rows]


def save(uid: int, role: str, content: str):
    db.execute("INSERT INTO messages (user_id, role, content, created_at) VALUES (?, ?, ?, ?)",
               (uid, role, content, datetime.now().isoformat(timespec="seconds")))
    db.commit()


async def ask_claude(uid: int, text: str) -> str:
    messages = history(uid) + [{"role": "user", "content": text}]
    try:
        response = await claude.beta.messages.create(
            model=MODEL,
            max_tokens=16000,
            # Tizim prompti keshlanadi — har xabarda arzonroq va tezroq
            system=[{"type": "text", "text": SYSTEM_PROMPT, "cache_control": {"type": "ephemeral"}}],
            messages=messages,
            output_config={"effort": "low"},   # chat uchun tez va tejamkor
            # Xavfsizlik filtri rad etsa, so'rov avtomatik boshqa modelda qayta bajariladi
            betas=["server-side-fallback-2026-07-01"],
            fallbacks="default",
        )
    except anthropic.RateLimitError:
        return "⏳ Hozir so'rovlar juda ko'p. Bir daqiqadan so'ng qayta yozing yoki operatorga murojaat qiling."
    except anthropic.APIStatusError as e:
        logging.error("Claude API xatosi %s: %s", e.status_code, e.message)
        return "⚠️ Texnik nosozlik. Iltimos, «👨‍💼 Operator» tugmasini bosing."
    except anthropic.APIConnectionError as e:
        logging.error("Claude API bilan aloqa yo'q: %s", e)
        return "⚠️ Aloqa uzildi. Birozdan so'ng qayta urinib ko'ring."

    if response.stop_reason == "refusal":
        return "Kechirasiz, bu savolga javob bera olmayman. Operator yordam beradi — «👨‍💼 Operator» ni bosing."

    answer = "".join(b.text for b in response.content if b.type == "text").strip()
    if not answer:
        return "Kechirasiz, javob tayyorlay olmadim. Savolni boshqacha yozib ko'ring."
    save(uid, "user", text)
    save(uid, "assistant", answer)
    return answer


def chunks(text: str, size: int = 4000):
    """Telegram xabari 4096 belgidan oshmasligi kerak."""
    return [text[i:i + size] for i in range(0, len(text), size)] or [""]


router = Router()


@router.message(CommandStart(), F.chat.type == ChatType.PRIVATE)
async def start(message: Message):
    db.execute("DELETE FROM operator_mode WHERE user_id = ?", (message.from_user.id,))
    db.commit()
    await message.answer(
        f"Assalomu alaykum, {message.from_user.first_name}! 👋\n"
        "Men kompaniyamizning AI yordamchisiman. Narxlar, yetkazib berish, to'lov, kafolat — "
        "istalgan savolingizni yozing.\n\nЗдравствуйте! Можете писать и на русском 🙂",
        reply_markup=menu(),
    )


@router.message(Command("clear"), F.chat.type == ChatType.PRIVATE)
async def clear(message: Message):
    db.execute("DELETE FROM messages WHERE user_id = ?", (message.from_user.id,))
    db.commit()
    await message.answer("🧹 Suhbat tarixi tozalandi.")


@router.message(Command("stats"), F.from_user.id.in_(ADMIN_IDS))
async def stats(message: Message):
    users = db.execute("SELECT COUNT(DISTINCT user_id) FROM messages").fetchone()[0]
    total = db.execute("SELECT COUNT(*) FROM messages WHERE role = 'user'").fetchone()[0]
    today = db.execute("SELECT COUNT(*) FROM messages WHERE role = 'user' AND created_at LIKE ?",
                       (datetime.now().date().isoformat() + "%",)).fetchone()[0]
    waiting = db.execute("SELECT COUNT(*) FROM operator_mode").fetchone()[0]
    await message.answer(f"📊 Mijozlar: {users}\nSavollar: {total} (bugun {today})\nOperatorda: {waiting}")


@router.message(F.text == OPERATOR_BTN, F.chat.type == ChatType.PRIVATE)
async def to_operator(message: Message, bot: Bot):
    uid = message.from_user.id
    db.execute("INSERT OR IGNORE INTO operator_mode VALUES (?)", (uid,))
    db.commit()
    await message.answer("👨‍💼 Operatorga ulandingiz. Savolingizni yozing — tez orada javob beradi.",
                         reply_markup=menu(operator=True))
    if OPERATOR_CHAT_ID:
        last = history(uid)[-6:]
        context = "\n".join(f"{'👤' if m['role'] == 'user' else '🤖'} {m['content'][:200]}" for m in last)
        await bot.send_message(
            OPERATOR_CHAT_ID,
            f"🔔 Yangi murojaat\n👤 {message.from_user.full_name} (@{message.from_user.username or '—'})\n"
            f"#id{uid}\n\nOxirgi suhbat:\n{context or '—'}\n\nJavob berish uchun mijoz xabariga Reply qiling.",
        )


@router.message(F.text == BACK_BTN, F.chat.type == ChatType.PRIVATE)
async def back_to_ai(message: Message, bot: Bot):
    uid = message.from_user.id
    db.execute("DELETE FROM operator_mode WHERE user_id = ?", (uid,))
    db.commit()
    await message.answer("🤖 AI yordamchi yana xizmatingizda!", reply_markup=menu())
    if OPERATOR_CHAT_ID:
        await bot.send_message(OPERATOR_CHAT_ID, f"✅ #id{uid} suhbatni yakunladi.")


# Operator javobi: operator chatida bot xabariga Reply qilinganda
@router.message(F.chat.id == OPERATOR_CHAT_ID, F.reply_to_message)
async def operator_reply(message: Message, bot: Bot):
    source = message.reply_to_message.text or message.reply_to_message.caption or ""
    found = re.search(r"#id(\d+)", source)
    if not found:
        return
    uid = int(found.group(1))
    await bot.copy_message(uid, message.chat.id, message.message_id)
    await message.react([ReactionTypeEmoji(emoji="👍")])


@router.message(F.chat.type == ChatType.PRIVATE)
async def handle(message: Message, bot: Bot):
    uid = message.from_user.id

    if in_operator_mode(uid):
        if not OPERATOR_CHAT_ID:
            return await message.answer("Operator hozircha mavjud emas.")
        header = f"👤 {message.from_user.full_name} #id{uid}"
        if message.text:
            await bot.send_message(OPERATOR_CHAT_ID, f"{header}\n\n{message.text}")
        else:  # rasm, ovoz, fayl
            await bot.send_message(OPERATOR_CHAT_ID, header)
            await bot.copy_message(OPERATOR_CHAT_ID, message.chat.id, message.message_id,
                                   caption=f"{message.caption or ''}\n\n{header}".strip())
        return

    if not message.text:
        return await message.answer("Hozircha faqat matnli savollarga javob beraman ✍️")

    await bot.send_chat_action(message.chat.id, ChatAction.TYPING)
    answer = await ask_claude(uid, message.text)
    for part in chunks(answer):
        await message.answer(part, reply_markup=menu())


async def main():
    logging.basicConfig(level=logging.INFO)
    bot = Bot(BOT_TOKEN)   # AI javoblari oddiy matn — HTML rejimi kerak emas
    dp = Dispatcher()
    dp.include_router(router)
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
