<?php
// new-sale.php - Deprecated, see new-project.php. Kept as a redirect for
// old bookmarks/links (there's no more per-unit "sell" flow - a project is
// created directly for a client, with no unit inventory involved).
include 'db.php';
header('Location: new-project.php');
exit;
