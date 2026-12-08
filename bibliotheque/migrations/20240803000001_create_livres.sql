CREATE TABLE IF NOT EXISTS livres (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    id_auteur INTEGER NOT NULL,
    role_auteur VARCHAR(50) NOT NULL DEFAULT 'auteur'
        CHECK (role_auteur = 'auteur'),
    content TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (id_auteur, role_auteur)
        REFERENCES utilisateurs(id, role)
        ON DELETE CASCADE
);