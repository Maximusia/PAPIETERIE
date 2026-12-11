<?php
$db = new PDO("sqlite:database.sqlite");
$result = $db->query("SELECT * FROM _migrations");
print_r($result->fetchAll(PDO::FETCH_ASSOC));
