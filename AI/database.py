"""
MySQL access for the AI service (recommender training + chatbot).
Every function opens and closes its own connection, so a dropped
connection never takes the service down.
"""

from contextlib import contextmanager
from decimal import Decimal

import pymysql

from config import DB


@contextmanager
def connection():
    conn = pymysql.connect(
        host=DB["host"],
        port=DB["port"],
        user=DB["user"],
        password=DB["password"],
        database=DB["database"],
        cursorclass=pymysql.cursors.DictCursor,
        charset="utf8mb4",
        connect_timeout=5,
        autocommit=True,
    )
    try:
        yield conn
    finally:
        conn.close()


def query(sql: str, params: tuple = ()) -> list[dict]:
    with connection() as conn, conn.cursor() as cur:
        cur.execute(sql, params)
        return list(cur.fetchall())


def query_one(sql: str, params: tuple = ()) -> dict | None:
    rows = query(sql, params)
    return rows[0] if rows else None


def execute(sql: str, params: tuple = ()) -> None:
    with connection() as conn, conn.cursor() as cur:
        cur.execute(sql, params)


def _num(value) -> float:
    if value is None:
        return 0.0
    if isinstance(value, Decimal):
        return float(value)
    return float(value)


# ---------------------------------------------------------------------------
# Account facts the chatbot may report (read-only)
# ---------------------------------------------------------------------------

def get_wallet(user_id: int) -> dict:
    row = query_one(
        "SELECT balance, held_balance, withdrawal_hold FROM wallets WHERE user_id = %s",
        (user_id,),
    )
    if not row:
        return {"balance": 0.0, "held_balance": 0.0, "withdrawal_hold": 0.0}
    return {k: _num(v) for k, v in row.items()}


def get_completed_jobs(user_id: int) -> int:
    row = query_one(
        "SELECT COUNT(*) AS total FROM applications WHERE student_id = %s AND status = 'completed'",
        (user_id,),
    )
    return int(row["total"]) if row else 0


def get_pending_withdrawals(user_id: int) -> float:
    row = query_one(
        "SELECT COALESCE(SUM(amount), 0) AS total FROM withdrawals WHERE user_id = %s AND status = 'pending'",
        (user_id,),
    )
    return _num(row["total"]) if row else 0.0


def get_application_summary(user_id: int) -> dict:
    rows = query(
        "SELECT status, COUNT(*) AS c FROM applications WHERE student_id = %s GROUP BY status",
        (user_id,),
    )
    return {r["status"]: int(r["c"]) for r in rows}


# ---------------------------------------------------------------------------
# Chat history (table chatbot_messages: id, user_id, role, message, created_at)
# ---------------------------------------------------------------------------

def save_message(user_id: int, role: str, message: str) -> None:
    execute(
        "INSERT INTO chatbot_messages (user_id, role, message) VALUES (%s, %s, %s)",
        (user_id, role, message),
    )


def get_history(user_id: int, limit: int = 10) -> list[dict]:
    rows = query(
        """
        SELECT role, message, created_at
        FROM chatbot_messages
        WHERE user_id = %s
        ORDER BY id DESC
        LIMIT %s
        """,
        (user_id, limit),
    )
    rows.reverse()
    for r in rows:
        if r.get("created_at") is not None:
            r["created_at"] = r["created_at"].isoformat(sep=" ")
    return rows


def clear_history(user_id: int) -> None:
    execute("DELETE FROM chatbot_messages WHERE user_id = %s", (user_id,))
