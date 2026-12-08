CREATE TABLE IF NOT EXISTS livres (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    id_auteur INTEGER NOT NULL,
    role_auteur VARCHAR(50) NOT NULL DEFAULT 'gestionnaire'
        CHECK (role_auteur = 'gestionnaire'),
    content TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (id_auteur, role_auteur)
        REFERENCES utilisateurs(id, role)
        ON DELETE CASCADE
);

INSERT INTO livres (title, id_auteur, content) VALUES
    ('Lakestone', 2, 'On suivra l''histoire de Kai et Iris'),
    ('The Last Voyage', 2, 'On suivra l''histoire de Kai et Iris'),
    ('Hauting Adeline', 2, 'On suivra l''histoire de Zade et de sa souris');