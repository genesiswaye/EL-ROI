"""
Questions about the user's *own account numbers* are answered straight from
the database (exact and instant), instead of asking the language model to
guess. Everything else goes to the LLM with the StudentLancer prompt.
"""

import re

_PATTERNS = [
    ("wallet_balance", r"\b(my|wallet)\s+balance\b|\bhow much (money )?(do i have|is in my wallet)\b"),
    ("pending_withdrawals", r"\bpending withdrawals?\b|\bwithdrawals? (still )?pending\b"),
    ("completed_jobs", r"\b(how many|my) (jobs? )?(have i )?completed\b|\bcompleted jobs\b"),
    ("application_status", r"\b(my|status of my) applications?\b|\bapplication status\b"),
]


def detect_intent(message: str) -> str:
    text = (message or "").lower()
    for intent, pattern in _PATTERNS:
        if re.search(pattern, text):
            return intent
    return "general"
