<?php
// Removed: old debug endpoint with no ownership or CSRF checks.
// Work is accepted through applications/review_submission.php. Safe to delete.
http_response_code(404);
exit();
