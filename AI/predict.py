"""
Score a single (student, job) profile from the command line - for testing.

    python predict.py <required_skills> <matched_skills> <rating> <review_count> <completed_jobs>

Example:
    python predict.py 4 3 4.5 2 1
The web application does NOT use this script; it calls the AI service.
"""

import sys

import recommender

if len(sys.argv) != 6:
    print(__doc__)
    sys.exit(1)

required, matched, rating, reviews, completed = sys.argv[1:]
item = {
    "required_skills": int(required),
    "matched_skills": int(matched),
    "rating": float(rating),
    "review_count": int(reviews),
    "completed_jobs": int(completed),
}
print(recommender.score([item])[0])
