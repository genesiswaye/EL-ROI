"""
StudentLancer chatbot.

Flow: account questions (balance, withdrawals, completed jobs, applications)
are answered from the database; everything else goes to the hosted LLM with
the StudentLancer system prompt, the user's role and recent history.

The user identity (user_id, role, name) comes from the PHP session via the
authenticated proxy (AI/frontend/chat_api.php) - never from the browser.
"""

import logging
import time

from chatbot.intents import detect_intent
from chatbot.llm import LLMError, chat_completion
from chatbot.prompt import SYSTEM_PROMPT
from database import (
    get_application_summary,
    get_completed_jobs,
    get_history,
    get_pending_withdrawals,
    get_wallet,
    save_message,
)

log = logging.getLogger("studentlancer.chatbot")

MAX_MESSAGE_CHARS = 2000
HISTORY_TURNS = 8

UNAVAILABLE_REPLY = (
    "Sorry, the StudentLancer assistant can't reach its language model right now. "
    "Please try again in a minute. Everything else on the platform keeps working normally."
)


def _naira(value: float) -> str:
    return f"₦{value:,.2f}"


def _account_answer(intent: str, user_id: int, role: str) -> str | None:
    if intent == "wallet_balance":
        w = get_wallet(user_id)
        reply = f"Your available wallet balance is {_naira(w['balance'])}."
        if w["held_balance"] > 0:
            reply += f" {_naira(w['held_balance'])} is held in escrow for jobs in progress."
        if w["withdrawal_hold"] > 0:
            reply += f" {_naira(w['withdrawal_hold'])} is reserved for withdrawals awaiting admin approval."
        return reply

    if intent == "pending_withdrawals":
        pending = get_pending_withdrawals(user_id)
        if pending <= 0:
            return "You have no withdrawals waiting for approval."
        return (f"You have {_naira(pending)} in withdrawals waiting for admin approval. "
                "If a request is rejected, the money returns to your wallet balance.")

    if role != "student" and intent in ("completed_jobs", "application_status"):
        return ("Applying for and completing jobs is for student accounts. As an employer you can "
                "track your posted jobs under My Jobs and their applicants under View Applications.")

    if intent == "completed_jobs":
        n = get_completed_jobs(user_id)
        return f"You have completed {n} job{'s' if n != 1 else ''} on StudentLancer."

    if intent == "application_status":
        summary = get_application_summary(user_id)
        if not summary:
            return "You haven't applied for any jobs yet. Browse Jobs shows open jobs ranked by your AI match score."
        labels = {"pending": "awaiting a decision", "accepted": "hired / in progress",
                  "completed": "completed", "rejected": "not selected"}
        parts = [f"{count} {labels.get(status, status)}" for status, count in summary.items()]
        return "Your applications: " + ", ".join(parts) + ". Open My Applications for details."

    return None


def _history_for_llm(user_id: int) -> list[dict]:
    """Stored rows use the column name `message`; the API expects `content`."""
    out = []
    for row in get_history(user_id, HISTORY_TURNS):
        role = row.get("role")
        text = (row.get("message") or "").strip()
        if role in ("user", "assistant") and text:
            out.append({"role": role, "content": text})
    return out


async def process_chat(user_id: int, role: str, name: str, message: str) -> dict:
    message = (message or "").strip()[:MAX_MESSAGE_CHARS]
    if not message:
        return {"reply": "Please type a question.", "source": "validation"}

    intent = detect_intent(message)
    direct = _account_answer(intent, user_id, role)
    if direct is not None:
        save_message(user_id, "user", message)
        save_message(user_id, "assistant", direct)
        return {"reply": direct, "source": "account"}

    role_label = {"student": "a student", "lecturer": "a lecturer", "company": "a company"}.get(role, "a user")
    context = (
        f"\n\nCURRENT USER\nYou are talking to {name or 'a StudentLancer user'}, who is {role_label} "
        f"on StudentLancer. Tailor guidance to that role."
    )

    messages = [{"role": "system", "content": SYSTEM_PROMPT + context}]
    messages.extend(_history_for_llm(user_id))
    messages.append({"role": "user", "content": message})

    started = time.monotonic()
    try:
        reply = await chat_completion(messages)
    except LLMError as exc:
        log.warning("LLM unavailable for user %s: %s", user_id, exc)
        return {"reply": UNAVAILABLE_REPLY, "source": "error"}
    log.info("LLM reply for user %s in %.2fs", user_id, time.monotonic() - started)

    save_message(user_id, "user", message)
    save_message(user_id, "assistant", reply)
    return {"reply": reply, "source": "llm"}
