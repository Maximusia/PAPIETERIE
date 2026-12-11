<?php
$db = new PDO("sqlite:database.sqlite");

foreach (["livres", "categories"] as $table) {
    echo "\n--- $table ---\n";
    $result = $db->query("PRAGMA table_info($table)");
    print_r($result->fetchAll(PDO::FETCH_ASSOC));
}
