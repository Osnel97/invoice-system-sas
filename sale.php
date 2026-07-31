<?php
// sale.php - Deprecated, see project.php. Kept as a redirect for old
// bookmarks/links (the id param means the same thing on both).
include 'db.php';
$id = (int)($_GET['id'] ?? 0);
header('Location: project.php?id=' . $id);
exit;
