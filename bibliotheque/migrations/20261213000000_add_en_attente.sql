PRAGMA foreign_keys = OFF;

ALTER TABLE lectures_details RENAME TO lectures_details_old;
ALTER TABLE lectures RENAME TO lectures_old;

CREATE TABLE lectures (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_lecteur INTEGER NOT NULL,
    role_lecteur VARCHAR(50) NOT NULL DEFAULT 'lecteur'
        CHECK (role_lecteur = 'lecteur'),
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours'
        CHECK (statut IN ('en_cours', 'en_attente', 'termine')),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (id_lecteur, role_lecteur)
        REFERENCES utilisateurs(id, role)
        ON DELETE CASCADE
);

CREATE TABLE lectures_details (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_lecture INTEGER NOT NULL,
    id_livre INTEGER NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours'
        CHECK (statut IN ('en_cours', 'en_attente', 'termine')),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    UNIQUE (id_lecture, id_livre),

    FOREIGN KEY (id_lecture)
        REFERENCES lectures(id)
        ON DELETE CASCADE,
    FOREIGN KEY (id_livre)
        REFERENCES livres(id)
        ON DELETE CASCADE
);

INSERT INTO lectures (id, id_lecteur, role_lecteur, statut, created_at, updated_at)
SELECT id, id_lecteur, role_lecteur, statut, created_at, updated_at
FROM lectures_old;

INSERT INTO lectures_details (id, id_lecture, id_livre, statut, created_at, updated_at)
SELECT id, id_lecture, id_livre, statut, created_at, updated_at
FROM lectures_details_old;

DROP TABLE lectures_details_old;
DROP TABLE lectures_old;

PRAGMA foreign_keys = ON;
