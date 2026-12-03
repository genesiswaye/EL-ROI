"""
Train the StudentLancer match model (logistic regression).

    python train_model.py            # train, validate, save if it passes
    python train_model.py --dry-run  # train and report, save nothing

Data
----
1. REAL: every application with a hiring decision in the database.
   label 1 = hired (accepted / in_progress / submitted / completed)
   label 0 = not chosen (rejected)
   Pending applications are excluded (no decision yet).
   Rating and completed jobs are taken *as they were when the student
   applied* (reviews/completions dated before the application), so the model
   does not learn from information that only existed after the hire.
   Limitation: skill lists have no history, so current skills are used.

2. SEED: the documented rule-based prior from seed_data.py, down-weighted.
   Its total weight shrinks as real decisions accumulate, so real data takes
   over: seed_total_weight = max(30, 200 - 2 * n_real).

Safety
------
The new model is only saved if it is monotonic in the expected direction
(more matching skills / higher rating / more completed jobs never lowers the
score). Otherwise the previous model is kept and the script exits with code 2.
"""

import argparse
import csv
import json
import sys
from datetime import datetime

import joblib
import numpy as np
import sklearn
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, log_loss, roc_auc_score
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler

import seed_data
from config import MODEL_META_PATH, MODEL_PATH, TRAINING_EXPORT_PATH
from database import execute, query
from features import FEATURE_NAMES, build_features

HIRED = ("accepted", "in_progress", "submitted", "completed")

REAL_SQL = """
SELECT
    a.id AS application_id,
    a.status,
    (SELECT COUNT(*) FROM job_skills js WHERE js.job_id = a.job_id) AS required_skills,
    (SELECT COUNT(*) FROM job_skills js
       JOIN student_skills ss ON ss.skill_id = js.skill_id AND ss.user_id = a.student_id
      WHERE js.job_id = a.job_id) AS matched_skills,
    (SELECT AVG(r.rating) FROM reviews r
      WHERE r.reviewee_id = a.student_id AND r.created_at < a.created_at) AS rating,
    (SELECT COUNT(*) FROM reviews r
      WHERE r.reviewee_id = a.student_id AND r.created_at < a.created_at) AS review_count,
    (SELECT COUNT(DISTINCT a2.id) FROM applications a2
       JOIN work_submissions ws ON ws.application_id = a2.id AND ws.status = 'accepted'
      WHERE a2.student_id = a.student_id AND a2.status = 'completed'
        AND ws.created_at < a.created_at) AS completed_jobs
FROM applications a
WHERE a.status IN ('accepted', 'in_progress', 'submitted', 'completed', 'rejected')
ORDER BY a.id
"""


def new_pipeline() -> Pipeline:
    return Pipeline([
        ("scaler", StandardScaler()),
        ("model", LogisticRegression(C=1.0, max_iter=1000)),
    ])


def load_real():
    rows = query(REAL_SQL)
    X, y, export = [], [], []
    for r in rows:
        raw = {
            "required_skills": r["required_skills"],
            "matched_skills": r["matched_skills"],
            "rating": r["rating"],
            "review_count": r["review_count"],
            "completed_jobs": r["completed_jobs"],
        }
        label = 1 if r["status"] in HIRED else 0
        feats = build_features(raw)
        X.append(feats)
        y.append(label)
        export.append({"application_id": r["application_id"], **dict(zip(FEATURE_NAMES, feats)), "hired": label})
    return np.array(X, dtype=float).reshape(-1, len(FEATURE_NAMES)), np.array(y, dtype=int), export


def load_seed():
    rows = seed_data.generate()
    X = np.array([build_features(raw) for raw, _ in rows], dtype=float)
    y = np.array([label for _, label in rows], dtype=int)
    return X, y


def combine(X_real, y_real, X_seed, y_seed):
    n_real = len(y_real)
    seed_total = max(30.0, 200.0 - 2.0 * n_real)
    w_seed = seed_total / len(y_seed)
    X = np.vstack([X_real, X_seed]) if n_real else X_seed
    y = np.concatenate([y_real, y_seed]) if n_real else y_seed
    w = np.concatenate([np.ones(n_real), np.full(len(y_seed), w_seed)])
    return X, y, w, w_seed


def probe_monotonic(model) -> list[str]:
    """Check the model never rewards a worse profile. Returns a list of problems."""
    def p(skill_match, matched, rating, completed):
        return float(model.predict_proba(np.array([[skill_match, matched, rating, np.log1p(completed)]]))[0][1])

    problems = []
    skills = [p(0.0, 0, 4.0, 1), p(0.5, 1, 4.0, 1), p(1.0, 2, 4.0, 1)]
    if not (skills[0] < skills[1] < skills[2]):
        problems.append(f"skill match is not rewarded: {[round(s, 3) for s in skills]}")
    ratings = [p(0.5, 1, 2.0, 1), p(0.5, 1, 3.0, 1), p(0.5, 1, 5.0, 1)]
    if not (ratings[0] <= ratings[1] <= ratings[2]):
        problems.append(f"rating is not rewarded: {[round(s, 3) for s in ratings]}")
    completed = [p(0.5, 1, 4.0, 0), p(0.5, 1, 4.0, 3), p(0.5, 1, 4.0, 10)]
    if not (completed[0] <= completed[1] <= completed[2]):
        problems.append(f"completed jobs are not rewarded: {[round(s, 3) for s in completed]}")
    return problems


def evaluate_on_real(X_real, y_real, X_seed, y_seed) -> dict:
    """Leave-one-out on the real decisions (each real row predicted by a model
    that never saw it). The only honest test possible with this little data."""
    n = len(y_real)
    if n < 3 or len(set(y_real)) < 2:
        return {"note": "not enough real decisions with both outcomes to evaluate"}
    preds = []
    for i in range(n):
        mask = np.arange(n) != i
        X, y, w, _ = combine(X_real[mask], y_real[mask], X_seed, y_seed)
        m = new_pipeline()
        m.fit(X, y, model__sample_weight=w)
        preds.append(float(m.predict_proba(X_real[i:i + 1])[0][1]))
    preds = np.array(preds)
    return {
        "method": "leave-one-out on real decisions",
        "n": int(n),
        "hired": int(y_real.sum()),
        "not_hired": int(n - y_real.sum()),
        "accuracy": round(float(accuracy_score(y_real, preds >= 0.5)), 3),
        "roc_auc": round(float(roc_auc_score(y_real, preds)), 3),
        "log_loss": round(float(log_loss(y_real, preds, labels=[0, 1])), 3),
    }


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    X_real, y_real, export = load_real()
    X_seed, y_seed = load_seed()
    X, y, w, w_seed = combine(X_real, y_real, X_seed, y_seed)

    print(f"Real decisions: {len(y_real)} (hired {int(y_real.sum())}, not hired {len(y_real) - int(y_real.sum())})")
    print(f"Seed rows: {len(y_seed)} at weight {w_seed:.3f} each (total {w_seed * len(y_seed):.0f})")

    model = new_pipeline()
    model.fit(X, y, model__sample_weight=w)

    coefs = dict(zip(FEATURE_NAMES, [round(float(c), 4) for c in model.named_steps["model"].coef_[0]]))
    print("Coefficients (standardised):", coefs)

    metrics = evaluate_on_real(X_real, y_real, X_seed, y_seed)
    print("Evaluation:", metrics)

    problems = probe_monotonic(model)
    if problems:
        print("REFUSED: the new model fails the sanity check; keeping the previous model.")
        for p in problems:
            print("  -", p)
        return 2

    if args.dry_run:
        print("Dry run: nothing saved.")
        return 0

    trained_at = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    joblib.dump(model, MODEL_PATH)

    meta = {
        "trained_at": trained_at,
        "algorithm": "LogisticRegression + StandardScaler",
        "sklearn_version": sklearn.__version__,
        "features": FEATURE_NAMES,
        "coefficients": coefs,
        "intercept": round(float(model.named_steps["model"].intercept_[0]), 4),
        "real_rows": int(len(y_real)),
        "seed_rows": int(len(y_seed)),
        "seed_weight_per_row": round(float(w_seed), 4),
        "evaluation": metrics,
    }
    MODEL_META_PATH.write_text(json.dumps(meta, indent=2))

    # Export the real training rows (ids + features only, no personal data)
    with open(TRAINING_EXPORT_PATH, "w", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=["application_id", *FEATURE_NAMES, "hired"])
        writer.writeheader()
        writer.writerows(export)

    # Tell PHP that cached scores are now outdated
    try:
        execute(
            "INSERT INTO ai_state (setting_key, setting_value) VALUES ('model_trained_at', %s) "
            "ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            (trained_at,),
        )
    except Exception as exc:  # ai_state is created by migration 001
        print("Warning: could not record training time in ai_state:", exc)

    print(f"Model saved to {MODEL_PATH.name} ({trained_at}).")
    return 0


if __name__ == "__main__":
    sys.exit(main())
