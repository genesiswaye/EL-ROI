"""
Shared configuration for the StudentLancer AI service.

Values come from environment variables, falling back to the project-root
.env file (the same file the PHP application reads).
"""

import os
from pathlib import Path

from dotenv import load_dotenv

AI_DIR = Path(__file__).resolve().parent
PROJECT_ROOT = AI_DIR.parent

# Real environment variables win over the .env file
load_dotenv(PROJECT_ROOT / ".env", override=False)


def env(key: str, default: str = "") -> str:
    value = os.getenv(key)
    return default if value is None or value == "" else value


DB = {
    "host": env("DB_HOST", "127.0.0.1"),
    "port": int(env("DB_PORT", "3306")),
    "user": env("DB_USER", "root"),
    "password": env("DB_PASS", ""),
    "database": env("DB_NAME", "finalyearproject_db"),
}

# Shared secret: PHP must send "Authorization: Bearer <token>"
AI_SERVICE_TOKEN = env("AI_SERVICE_TOKEN", "")

# Chatbot LLM - any OpenAI-compatible /chat/completions endpoint (default Groq)
LLM_API_BASE = env("LLM_API_BASE", "https://api.groq.com/openai/v1").rstrip("/")
LLM_API_KEY = env("LLM_API_KEY", "")
LLM_MODEL = env("LLM_MODEL", "llama-3.1-8b-instant")
LLM_TIMEOUT = float(env("LLM_TIMEOUT", "25"))

# The university this installation serves (shown in the chatbot's instructions)
UNIVERSITY_NAME = env("UNIVERSITY_NAME", "Covenant University")

MODEL_PATH = AI_DIR / "studentlancer_model.pkl"
MODEL_META_PATH = AI_DIR / "model_meta.json"
TRAINING_EXPORT_PATH = AI_DIR / "training_data.csv"
