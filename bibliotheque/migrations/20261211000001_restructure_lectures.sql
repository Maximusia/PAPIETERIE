
CREATE TABLE lectures_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_lecteur INTEGER NOT NULL,
    role_lecteur VARCHAR(50) NOT NULL DEFAULT 'lecteur'
        CHECK (role_lecteur = 'lecteur'),
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours'
        CHECK (statut IN ('en_cours', 'termine')),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (id_lecteur, role_lecteur)
        REFERENCES utilisateurs(id, role)
        ON DELETE CASCADE
);

INSERT INTO lectures_new (
    id, id_lecteur, role_lecteur, statut, created_at, updated_at
)
SELECT
    id, id_lecteur, role_lecteur, statut, created_at, updated_at
FROM lectures;

DROP TABLE lectures;

ALTER TABLE lectures_new RENAME TO lectures;
