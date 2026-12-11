<?php
$db = new PDO('sqlite:database.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->prepare("UPDATE livres SET prix = ? WHERE id = ?")
   ->execute([15000, 3]);

$db->prepare("
    INSERT INTO livres (title, id_auteur, role_auteur, content, prix)
    VALUES (?, ?, ?, ?, ?)
")->execute([
    'Livre de test',
    3,
    'auteur',
    'Contenu de test',
    10000
]);

echo "--- LIVRES POUR LE TEST ---\n";
foreach ($db->query("SELECT id, title, prix FROM livres") as $livre) {
    echo "{$livre['id']} | {$livre['title']} | {$livre['prix']} Ar\n";
}
