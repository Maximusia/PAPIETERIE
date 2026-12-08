CREATE TABLE IF NOT EXISTS utilisateurs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nom VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    role VARCHAR(50) NOT NULL
        CHECK (role IN ('utilisateur', 'gestionnaire', 'administrateur')),
    mot_de_passe TEXT NOT NULL, 
    UNIQUE (id, role)
);


INSERT INTO utilisateurs (nom, email, role, mot_de_passe) VALUES 
    ('Admin Bibliothèque', 'admin@biblio.com', 'administrateur', ''),
    ('Gestionnaire Livres', 'gestion@biblio.com', 'gestionnaire', ''),
    ('Lecteur Passionné', 'lecteur@biblio.com', 'utilisateur', '');