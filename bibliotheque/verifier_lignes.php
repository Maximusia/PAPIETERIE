<?php
$db = new PDO('sqlite:' . __DIR__ . '/database.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== COMMANDES ===\n";
print_r($db->query('SELECT * FROM commandes')->fetchAll(PDO::FETCH_ASSOC));

echo "\n=== LIGNES DE COMMANDES ===\n";
print_r($db->query('SELECT * FROM commande_lignes')->fetchAll(PDO::FETCH_ASSOC));
