"""
Minimal client for any OpenAI-compatible chat-completions API.

Default provider is Groq (free tier, hosted Llama models). Switching
provider only needs .env changes:
    LLM_API_BASE, LLM_API_KEY, LLM_MODEL
(e.g. OpenRouter, Together, a self-hosted Ollama at http://host:11434/v1).
"""

import httpx

from config import LLM_API_BASE, LLM_API_KEY, LLM_MODEL, LLM_TIMEOUT


class LLMError(RuntimeError):
    """Raised with a message that is safe to log (never contains the key)."""


async def chat_completion(messages: list[dict], max_tokens: int = 600, temperature: float = 0.4) -> str:
    if not LLM_API_KEY and "localhost" not in LLM_API_BASE and "127.0.0.1" not in LLM_API_BASE:
        raise LLMError("LLM_API_KEY is not configured")

    headers = {"Content-Type": "application/json"}
    if LLM_API_KEY:
        headers["Authorization"] = f"Bearer {LLM_API_KEY}"

    payload = {
        "model": LLM_MODEL,
        "messages": messages,
        "max_tokens": max_tokens,
        "temperature": temperature,
    }

    try:
        async with httpx.AsyncClient(timeout=httpx.Timeout(LLM_TIMEOUT, connect=5.0)) as client:
            resp = await client.post(f"{LLM_API_BASE}/chat/completions", json=payload, headers=headers)
    except httpx.TimeoutException as exc:
        raise LLMError("LLM request timed out") from exc
    except httpx.HTTPError as exc:
        raise LLMError(f"LLM connection error: {type(exc).__name__}") from exc

    if resp.status_code == 429:
        raise LLMError("LLM rate limit reached")
    if resp.status_code >= 400:
        raise LLMError(f"LLM returned HTTP {resp.status_code}: {resp.text[:200]}")

    try:
        content = resp.json()["choices"][0]["message"]["content"]
    except (ValueError, KeyError, IndexError, TypeError) as exc:
        raise LLMError("Unexpected LLM response format") from exc

    content = (content or "").strip()
    if not content:
        raise LLMError("LLM returned an empty reply")
    return content
