"""
Documented seed set ("prior") for the match model.

Why this exists
---------------
In December 2026 the platform had 24 labelled hiring decisions, 21 of them
hires, and most jobs had a single applicant. That is not enough signal for a
model to learn what a good match looks like: trained on it alone, logistic
regression produced a model that ranked students with NO matching skills
above students with ALL required skills.

The seed set encodes the matching rules StudentLancer was designed around:
  * more of the job's required skills  -> more likely to be hired
  * a higher review rating             -> more likely to be hired
  * more completed jobs                -> more likely to be hired (diminishing)

It is generated deterministically from those rules (fixed random seed), is
clearly separated from real data, and is down-weighted in training
(see train_model.py) so that real hiring decisions take over as they accumulate.
It is NOT presented as real platform data anywhere.
"""

import math
import random

# Rule weights (log-odds). Chosen so a full skill match is the dominant factor
# and reputation can partly compensate for a weaker skill match.
RULE_INTERCEPT = -2.2
RULE_SKILL_MATCH = 4.0   # 0 -> 1
RULE_RATING = 0.45       # per star above/below the neutral 3.0
RULE_COMPLETED = 0.55    # per log(1 + completed jobs)


def rule_probability(skill_match: float, rating: float, completed_jobs: int) -> float:
    z = (
        RULE_INTERCEPT
        + RULE_SKILL_MATCH * skill_match
        + RULE_RATING * ((rating if rating > 0 else 3.0) - 3.0)
        + RULE_COMPLETED * math.log1p(completed_jobs)
    )
    return 1.0 / (1.0 + math.exp(-z))


def generate(n: int = 600, seed: int = 2026) -> list[tuple[dict, int]]:
    """Return [(raw_item, label)] with raw items shaped like real ones."""
    rng = random.Random(seed)
    rows = []
    for _ in range(n):
        required = rng.choice([0, 1, 2, 2, 3, 3, 4, 5, 6])
        matched = rng.randint(0, required) if required else 0
        has_reviews = rng.random() < 0.55
        rating = round(rng.uniform(2.0, 5.0), 1) if has_reviews else 0.0
        completed = rng.choice([0, 0, 0, 1, 1, 2, 3, 5, 8, 12])

        skill_match = matched / required if required else 0.0
        p = rule_probability(skill_match, rating, completed)
        label = 1 if rng.random() < p else 0

        rows.append((
            {
                "required_skills": required,
                "matched_skills": matched,
                "rating": rating,
                "review_count": rng.randint(1, 6) if has_reviews else 0,
                "completed_jobs": completed,
            },
            label,
        ))
    return rows
