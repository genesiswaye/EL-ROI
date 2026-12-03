"""
Scoring with the trained match model.

The model is loaded once and reloaded automatically when train_model.py
writes a new studentlancer_model.pkl, so retraining needs no restart.
"""

import json
import threading

import joblib
import numpy as np

from config import MODEL_META_PATH, MODEL_PATH
from features import build_features

_lock = threading.Lock()
_model = None
_mtime = None


class ModelUnavailable(RuntimeError):
    pass


def _load():
    global _model, _mtime
    try:
        mtime = MODEL_PATH.stat().st_mtime
    except FileNotFoundError as exc:
        raise ModelUnavailable("No trained model found. Run: python train_model.py") from exc
    with _lock:
        if _model is None or mtime != _mtime:
            _model = joblib.load(MODEL_PATH)
            _mtime = mtime
    return _model


def model_info() -> dict:
    try:
        _load()
        meta = json.loads(MODEL_META_PATH.read_text()) if MODEL_META_PATH.exists() else {}
        return {"loaded": True, "trained_at": meta.get("trained_at"), "real_rows": meta.get("real_rows")}
    except Exception as exc:  # surfaced on /health, never crashes the service
        return {"loaded": False, "error": str(exc)}


def score(items: list[dict]) -> list[float]:
    """Hire probability (0-100) for each raw item; same order as the input."""
    if not items:
        return []
    model = _load()
    X = np.array([build_features(item) for item in items], dtype=float)
    probs = model.predict_proba(X)[:, 1]
    return [round(float(p) * 100, 2) for p in probs]
