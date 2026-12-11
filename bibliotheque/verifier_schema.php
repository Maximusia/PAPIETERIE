<?php
$db = new PDO("sqlite:database.sqlite");

foreach (["lectures", "lectures_details"] as $table) {
    echo "\n--- $table ---\n";
    $result = $db->query("PRAGMA table_info($table)");
    print_r($result->fetchAll(PDO::FETCH_ASSOC));
}

echo "\n--- Vérification des clés étrangères ---\n";
foreach (["lectures", "lectures_details"] as $table) {
    echo "\n$table :\n";
    print_r($db->query("PRAGMA foreign_key_list($table)")->fetchAll(PDO::FETCH_ASSOC));
}
