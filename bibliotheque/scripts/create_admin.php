<?php

declare(strict_types=1);

$dbPath = __DIR__ . '/../database.sqlite';

if (!file_exists($dbPath)) {
    exit("La base de données n'existe pas.\n");
}

$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$nom = trim(readline("Nom de l'administrateur : "));
$email = trim(readline("Email : "));
$motDePasse = readline("Mot de passe : ");

if (
    $nom === '' ||
    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    strlen($motDePasse) < 8
) {
    exit("Informations invalides. Le mot de passe doit contenir au moins 8 caractères.\n");
}

$stmt = $db->prepare(
    'SELECT id FROM utilisateurs WHERE email = ?'
);
$stmt->execute([$email]);

if ($stmt->fetch()) {
    exit("Cette adresse email existe déjà.\n");
}

$hash = password_hash($motDePasse, PASSWORD_DEFAULT);

$stmt = $db->prepare(
    'INSERT INTO utilisateurs (nom, email, role, mot_de_passe)
     VALUES (?, ?, ?, ?)'
);

$stmt->execute([
    $nom,
    $email,
    'administrateur',
    $hash
]);

echo "Compte administrateur créé avec succès.\n";
