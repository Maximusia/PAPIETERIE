PRAGMA foreign_keys = OFF;

CREATE TABLE utilisateurs_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nom VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    role VARCHAR(50) NOT NULL
        CHECK (role IN ('lecteur', 'auteur', 'administrateur')),
    mot_de_passe TEXT NOT NULL,
    UNIQUE (id, role)
);

INSERT INTO utilisateurs_new (id, nom, email, role, mot_de_passe)
SELECT id, nom, email, role, mot_de_passe
FROM utilisateurs;

DROP TABLE utilisateurs;
ALTER TABLE utilisateurs_new RENAME TO utilisateurs;

PRAGMA foreign_keys = ON;
