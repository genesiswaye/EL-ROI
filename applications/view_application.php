<?php
// Removed: withdrew applications via GET (no CSRF protection).
// Replaced by applications/withdraw_application.php (POST). Safe to delete.
http_response_code(404);
exit();
