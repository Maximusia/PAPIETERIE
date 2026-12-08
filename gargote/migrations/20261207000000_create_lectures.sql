CREATE TABLE IF NOT EXISTS lectures (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_lecteur INTEGER NOT NULL,
    role_lecteur VARCHAR(50) NOT NULL DEFAULT 'utilisateur'
        CHECK (role_lecteur = 'utilisateur'),
    id_livre INTEGER NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours'
        CHECK (statut IN ('en_cours', 'termine')),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    UNIQUE (id_lecteur, id_livre),

    FOREIGN KEY (id_lecteur, role_lecteur)
        REFERENCES utilisateurs(id, role)
        ON DELETE CASCADE,
    FOREIGN KEY (id_livre)
        REFERENCES livres(id)
        ON DELETE CASCADE
);