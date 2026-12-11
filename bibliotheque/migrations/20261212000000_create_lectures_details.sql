PRAGMA foreign_keys = OFF;

ALTER TABLE lectures RENAME TO lectures_legacy;

CREATE TABLE lectures (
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

CREATE TABLE lectures_details (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_lecture INTEGER NOT NULL,
    id_livre INTEGER NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours'
        CHECK (statut IN ('en_cours', 'termine')),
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

INSERT INTO lectures (
    id_lecteur, role_lecteur, statut, created_at, updated_at
)
SELECT
    id_lecteur,
    role_lecteur,
    CASE
        WHEN SUM(CASE WHEN statut = 'termine' THEN 1 ELSE 0 END) = COUNT(*)
        THEN 'termine'
        ELSE 'en_cours'
    END,
    MIN(created_at),
    MAX(updated_at)
FROM lectures_legacy
GROUP BY id_lecteur, role_lecteur;

INSERT INTO lectures_details (
    id_lecture, id_livre, statut, created_at, updated_at
)
SELECT
    lectures.id,
    lectures_legacy.id_livre,
    lectures_legacy.statut,
    lectures_legacy.created_at,
    lectures_legacy.updated_at
FROM lectures_legacy
INNER JOIN lectures ON lectures.id_lecteur = lectures_legacy.id_lecteur;

DROP TABLE lectures_legacy;

PRAGMA foreign_keys = ON;
