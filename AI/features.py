"""
Feature definition for the StudentLancer match model.

The PHP side (includes/ai_client.php -> sl_ai_features) sends these raw
values for each (student, job) pair; this module turns them into the model's
input vector. Training uses exactly the same transformation.

Raw inputs
----------
required_skills  number of skills the job lists
matched_skills   how many of those the student has
rating           student's average review rating (0 when unrated)
review_count     number of reviews the student has received
completed_jobs   number of jobs the student has completed on the platform

Model features
--------------
skill_match      matched / required (0..1); 0 when the job lists no skills
matched_skills   matched count, capped at 10
rating           average rating 1..5; students with no reviews get the neutral
                 NEUTRAL_RATING (3.0) so "unrated" is neither rewarded nor punished
completed_jobs   log(1 + completed), so the 1st job matters more than the 30th
"""

import math

FEATURE_NAMES = ["skill_match", "matched_skills", "rating", "completed_jobs"]

NEUTRAL_RATING = 3.0


def _num(value, default=0.0) -> float:
    try:
        if value is None:
            return default
        f = float(value)
        return default if math.isnan(f) or math.isinf(f) else f
    except (TypeError, ValueError):
        return default


def build_features(raw: dict) -> list[float]:
    """Turn one raw item into the model vector. Missing values never crash."""
    required = max(0, int(_num(raw.get("required_skills"))))
    matched = max(0, int(_num(raw.get("matched_skills"))))
    if required:
        matched = min(matched, required)

    rating = _num(raw.get("rating"))
    if rating <= 0 or int(_num(raw.get("review_count"), 1)) <= 0:
        rating = NEUTRAL_RATING
    rating = min(max(rating, 1.0), 5.0)

    completed = max(0.0, _num(raw.get("completed_jobs")))

    return [
        (matched / required) if required else 0.0,
        float(min(matched, 10)),
        rating,
        math.log1p(completed),
    ]
