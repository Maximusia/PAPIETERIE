<?php
$db = new PDO('sqlite:database.sqlite');

foreach (['commandes', 'commande_lignes'] as $table) {
    echo "\n--- $table ---\n";

    foreach ($db->query("PRAGMA table_info($table)") as $colonne) {
        echo $colonne['name'] . ' : ' . $colonne['type'] . PHP_EOL;
    }
}

echo "\n--- STATUTS ---\n";

foreach ($db->query('SELECT DISTINCT statut FROM commandes') as $row) {
    echo $row['statut'] . PHP_EOL;
}
