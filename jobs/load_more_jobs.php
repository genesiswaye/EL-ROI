<?php
// Kept for old links: "Load More" now uses browse_jobs.php?partial=1 so it
// shares the same login check, filters and AI ordering.
$_GET["partial"] = "1";
require __DIR__ . "/browse_jobs.php";
