"""
StudentLancer AI service (FastAPI).

Endpoints (all except /health need "Authorization: Bearer <AI_SERVICE_TOKEN>"):
    GET  /health                    service + model status (no secrets)
    POST /score                     AI match scores for (student, job) pairs
    POST /chat                      chatbot reply for the signed-in user
    GET  /chat/history/{user_id}    recent chatbot messages
    DELETE /chat/history/{user_id}  clear a user's chatbot history

Only the PHP application talks to this service (server-to-server). Browsers
never call it directly, so it should listen on 127.0.0.1 only:
    uvicorn ai_server:app --host 127.0.0.1 --port 8000
"""

import hmac
import logging
import time
from collections import defaultdict, deque

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, Field

import recommender
from chatbot.chatbot_handler import process_chat
from config import AI_SERVICE_TOKEN, LLM_API_KEY, LLM_MODEL
from database import clear_history, get_history

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(name)s: %(message)s")
log = logging.getLogger("studentlancer.ai")

app = FastAPI(title="StudentLancer AI service", docs_url=None, redoc_url=None, openapi_url=None)


# ---------------------------------------------------------------------------
# Auth: shared secret between PHP and this service
# ---------------------------------------------------------------------------

def require_token(authorization: str = Header(default="")) -> None:
    if not AI_SERVICE_TOKEN:
        log.error("AI_SERVICE_TOKEN is not set - refusing all requests")
        raise HTTPException(status_code=503, detail="AI service is not configured")
    expected = f"Bearer {AI_SERVICE_TOKEN}"
    if not hmac.compare_digest(authorization.encode(), expected.encode()):
        raise HTTPException(status_code=401, detail="Unauthorized")


# Simple per-user rate limit for the chatbot (protects the free LLM quota)
_RATE_WINDOW = 60.0
_RATE_MAX = 15
_recent: dict[int, deque] = defaultdict(deque)


def _rate_limited(user_id: int) -> bool:
    now = time.monotonic()
    q = _recent[user_id]
    while q and now - q[0] > _RATE_WINDOW:
        q.popleft()
    if len(q) >= _RATE_MAX:
        return True
    q.append(now)
    return False


# ---------------------------------------------------------------------------
# Schemas
# ---------------------------------------------------------------------------

class ScoreItem(BaseModel):
    student_id: int
    job_id: int
    required_skills: int = 0
    matched_skills: int = 0
    student_skills: int = 0
    rating: float | None = 0.0
    review_count: int = 0
    completed_jobs: int = 0


class ScoreRequest(BaseModel):
    items: list[ScoreItem] = Field(default_factory=list, max_length=2000)


class ChatRequest(BaseModel):
    user_id: int
    role: str = Field(pattern="^(student|lecturer|company)$")
    name: str = Field(default="", max_length=150)
    message: str = Field(min_length=1, max_length=4000)


# ---------------------------------------------------------------------------
# Routes
# ---------------------------------------------------------------------------

@app.get("/health")
def health():
    return {
        "status": "ok",
        "model": recommender.model_info(),
        "chatbot": {"llm_configured": bool(LLM_API_KEY), "model": LLM_MODEL},
    }


@app.post("/score", dependencies=[Depends(require_token)])
def score(req: ScoreRequest):
    items = [i.model_dump() for i in req.items]
    try:
        scores = recommender.score(items)
    except recommender.ModelUnavailable as exc:
        raise HTTPException(status_code=503, detail=str(exc))
    return {
        "scores": [
            {"student_id": i["student_id"], "job_id": i["job_id"], "score": s}
            for i, s in zip(items, scores)
        ]
    }


@app.post("/chat", dependencies=[Depends(require_token)])
async def chat(req: ChatRequest):
    if _rate_limited(req.user_id):
        return {"reply": "You're sending messages very quickly. Please wait a moment and try again.",
                "source": "rate_limit"}
    try:
        return await process_chat(req.user_id, req.role, req.name, req.message)
    except Exception:
        log.exception("Chat failed for user %s", req.user_id)
        raise HTTPException(status_code=500, detail="The assistant hit an unexpected error.")


@app.get("/chat/history/{user_id}", dependencies=[Depends(require_token)])
def chat_history(user_id: int, limit: int = 20):
    return {"messages": get_history(user_id, max(1, min(limit, 50)))}


@app.delete("/chat/history/{user_id}", dependencies=[Depends(require_token)])
def chat_history_clear(user_id: int):
    clear_history(user_id)
    return {"cleared": True}
