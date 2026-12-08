CREATE TABLE IF NOT EXISTS utilisateurs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nom VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    role VARCHAR(50) NOT NULL
        CHECK (role IN ('lecteur', 'auteur', 'administrateur')),
    mot_de_passe TEXT NOT NULL, 
    UNIQUE (id, role)
);
