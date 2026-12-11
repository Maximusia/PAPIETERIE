<?php
$db = new PDO('sqlite:database.sqlite');

echo "--- LIVRES DISPONIBLES ---\n";
foreach ($db->query("SELECT id, title, prix FROM livres") as $livre) {
    echo "ID: {$livre['id']} | {$livre['title']} | Prix: {$livre['prix']}\n";
}
